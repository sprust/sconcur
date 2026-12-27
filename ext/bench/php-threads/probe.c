/* A separate ZTS-only experiment, never linked into the released extension. */
#include "php.h"
#include "main/php_main.h"
#include "main/SAPI.h"
#include "Zend/zend_exceptions.h"
#include <stdint.h>
#include <stdlib.h>
#include <string.h>
#include <sys/syscall.h>
#include <time.h>
#include <unistd.h>

#ifndef ZTS
#error "The interpreter-thread probe requires ZTS PHP"
#endif

ZEND_TSRMLS_CACHE_DEFINE()

typedef struct {
    const char *filename;
    char *input;
    size_t input_bytes;
    char *output;
    size_t output_bytes;
    long thread_id;
    uint64_t started_ns;
    uint64_t finished_ns;
    uint64_t cpu_ns;
    int failed;
    int exit_status;
    uint64_t context_id;
} probe_job;

static __thread probe_job *current_job;

PHP_RINIT_FUNCTION(sconcur_thread_probe)
{
    ZEND_TSRMLS_CACHE_UPDATE();
    return SUCCESS;
}

extern void sconcur_probe_shutdown(void);

PHP_MSHUTDOWN_FUNCTION(sconcur_thread_probe)
{
    sconcur_probe_shutdown();
    return SUCCESS;
}

extern int sconcur_probe_dispatch(void *jobs, size_t stride, size_t count, int parallel);
extern uint64_t sconcur_probe_context_open(void);
extern void sconcur_probe_context_close(uint64_t id);
extern int sconcur_probe_timer(uint64_t id, uint64_t task, uint64_t delay_us);
typedef struct {
    uint64_t context_id;
    uint64_t task_id;
} probe_completion;
extern probe_completion sconcur_probe_wait(uint64_t id);
extern size_t sconcur_probe_context_count(void);
extern size_t sconcur_probe_timer_count(void);

static uint64_t clock_ns(clockid_t clock_id)
{
    struct timespec value;
    clock_gettime(clock_id, &value);
    return (uint64_t) value.tv_sec * 1000000000ULL + value.tv_nsec;
}

/* All bailout boundaries stay in C: a Zend longjmp must never cross Rust. */
void sconcur_probe_worker(void *opaque)
{
    probe_job *job = opaque;
    current_job = job;
    job->thread_id = syscall(SYS_gettid);
    job->context_id = sconcur_probe_context_open();
    job->started_ns = clock_ns(CLOCK_MONOTONIC);
    uint64_t cpu_started_ns = clock_ns(CLOCK_THREAD_CPUTIME_ID);

    ts_resource(0);
    ZEND_TSRMLS_CACHE_UPDATE();
    PG(expose_php) = false;
    PG(auto_globals_jit) = true;
    PG(enable_dl) = false;

    volatile int started = 0;
    zend_first_try {
        if (php_request_startup() == SUCCESS) {
            started = 1;
            PG(during_request_startup) = false;
            SG(sapi_started) = false;
            SG(headers_sent) = true;
            SG(request_info).no_headers = true;

            zend_file_handle file_handle;
            zend_stream_init_filename(&file_handle, job->filename);
            zval result;
            ZVAL_UNDEF(&result);

            if (zend_execute_scripts(ZEND_REQUIRE, &result, 1, &file_handle) == SUCCESS
                && Z_TYPE(result) == IS_STRING) {
                job->output_bytes = Z_STRLEN(result);
                job->output = malloc(job->output_bytes ? job->output_bytes : 1);
                if (job->output != NULL) {
                    memcpy(job->output, Z_STRVAL(result), job->output_bytes);
                    job->failed = 0;
                }
            }

            zval_ptr_dtor(&result);
        }
    } zend_catch {
        job->failed = 1;
    } zend_end_try();

    job->exit_status = EG(exit_status);

    if (started) {
        zend_first_try {
            php_request_shutdown(NULL);
        } zend_catch {
            job->failed = 1;
        } zend_end_try();
    }

    sconcur_probe_context_close(job->context_id);
    ts_free_thread();
    current_job = NULL;
    job->cpu_ns = clock_ns(CLOCK_THREAD_CPUTIME_ID) - cpu_started_ns;
    job->finished_ns = clock_ns(CLOCK_MONOTONIC);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_input, 0, 0, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(probe_input)
{
    ZEND_PARSE_PARAMETERS_NONE();
    if (current_job == NULL) {
        zend_throw_error(NULL, "probe_input is available only in a probe worker");
        RETURN_THROWS();
    }
    RETURN_STRINGL(current_job->input, current_job->input_bytes);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_thread_id, 0, 0, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(probe_thread_id)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_LONG(syscall(SYS_gettid));
}

PHP_FUNCTION(probe_context_id)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_LONG(current_job == NULL ? 0 : current_job->context_id);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_timer, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, task, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, delayUs, IS_LONG, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(probe_timer)
{
    zend_long task, delay_us;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_LONG(task)
        Z_PARAM_LONG(delay_us)
    ZEND_PARSE_PARAMETERS_END();
    if (current_job == NULL || task <= 0 || delay_us <= 0 || delay_us > 1000000) {
        zend_value_error("A worker timer needs a positive task and a delay up to 1000000 us");
        RETURN_THROWS();
    }
    RETURN_BOOL(sconcur_probe_timer(current_job->context_id, task, delay_us) == 0);
}

PHP_FUNCTION(probe_wait)
{
    ZEND_PARSE_PARAMETERS_NONE();
    if (current_job == NULL) {
        zend_throw_error(NULL, "probe_wait is available only in a probe worker");
        RETURN_THROWS();
    }
    probe_completion completion = sconcur_probe_wait(current_job->context_id);
    array_init(return_value);
    add_assoc_long(return_value, "context_id", completion.context_id);
    add_assoc_long(return_value, "task_id", completion.task_id);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_counts, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(probe_counts)
{
    ZEND_PARSE_PARAMETERS_NONE();
    array_init(return_value);
    add_assoc_long(return_value, "contexts", sconcur_probe_context_count());
    add_assoc_long(return_value, "timers", sconcur_probe_timer_count());
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_run, 0, 2, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, filename, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, inputs, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, parallel, _IS_BOOL, 0, "true")
ZEND_END_ARG_INFO()

PHP_FUNCTION(probe_run)
{
    char *filename;
    size_t filename_bytes;
    zval *inputs;
    bool parallel = true;

    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_PATH(filename, filename_bytes)
        Z_PARAM_ARRAY(inputs)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(parallel)
    ZEND_PARSE_PARAMETERS_END();

    size_t count = zend_hash_num_elements(Z_ARRVAL_P(inputs));
    if (current_job != NULL || count > 8) {
        zend_value_error("The probe supports up to eight workers and no nested run");
        RETURN_THROWS();
    }

    zval *input;
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(inputs), input) {
        if (Z_TYPE_P(input) != IS_STRING) {
            zend_argument_type_error(2, "must contain only strings");
            RETURN_THROWS();
        }
    } ZEND_HASH_FOREACH_END();

    char *owned_filename = strndup(filename, filename_bytes);
    probe_job *jobs = calloc(count ? count : 1, sizeof(probe_job));
    if (owned_filename == NULL || jobs == NULL) {
        free(owned_filename);
        free(jobs);
        zend_throw_error(NULL, "Cannot allocate probe jobs");
        RETURN_THROWS();
    }

    size_t index = 0;
    bool allocated = true;
    ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(inputs), input) {
        probe_job *job = &jobs[index++];
        job->filename = owned_filename;
        job->failed = 1;
        job->input_bytes = Z_STRLEN_P(input);
        job->input = malloc(job->input_bytes ? job->input_bytes : 1);
        if (job->input == NULL) {
            allocated = false;
            break;
        }
        memcpy(job->input, Z_STRVAL_P(input), job->input_bytes);
    } ZEND_HASH_FOREACH_END();

    int dispatched = allocated ? sconcur_probe_dispatch(jobs, sizeof(probe_job), count, parallel) : -1;
    array_init_size(return_value, count);
    for (index = 0; index < count; index++) {
        probe_job *job = &jobs[index];
        zval result;
        array_init(&result);
        add_assoc_bool(&result, "ok", dispatched == 0 && !job->failed);
        add_assoc_long(&result, "thread_id", job->thread_id);
        add_assoc_long(&result, "context_id", job->context_id);
        add_assoc_long(&result, "started_ns", job->started_ns);
        add_assoc_long(&result, "finished_ns", job->finished_ns);
        add_assoc_long(&result, "cpu_ns", job->cpu_ns);
        add_assoc_long(&result, "exit_status", job->exit_status);
        if (job->output != NULL) {
            add_assoc_stringl(&result, "value", job->output, job->output_bytes);
        } else {
            add_assoc_null(&result, "value");
        }
        add_next_index_zval(return_value, &result);
        free(job->input);
        free(job->output);
    }
    free(jobs);
    free(owned_filename);
}

static const zend_function_entry probe_functions[] = {
    ZEND_NS_FE("SConcur\\ThreadProbe", probe_input, arginfo_input)
    ZEND_NS_FE("SConcur\\ThreadProbe", probe_thread_id, arginfo_thread_id)
    ZEND_NS_FE("SConcur\\ThreadProbe", probe_context_id, arginfo_thread_id)
    ZEND_NS_FE("SConcur\\ThreadProbe", probe_run, arginfo_run)
    ZEND_NS_FE("SConcur\\ThreadProbe", probe_timer, arginfo_timer)
    ZEND_NS_FE("SConcur\\ThreadProbe", probe_wait, arginfo_counts)
    ZEND_NS_FE("SConcur\\ThreadProbe", probe_counts, arginfo_counts)
    ZEND_FE_END
};

zend_module_entry sconcur_thread_probe_module_entry = {
    STANDARD_MODULE_HEADER,
    "sconcur_thread_probe",
    probe_functions,
    NULL, PHP_MSHUTDOWN(sconcur_thread_probe), PHP_RINIT(sconcur_thread_probe), NULL, NULL,
    "0.0.0",
    STANDARD_MODULE_PROPERTIES
};

ZEND_GET_MODULE(sconcur_thread_probe)
