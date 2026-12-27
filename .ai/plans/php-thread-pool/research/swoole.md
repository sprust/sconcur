# Swoole coroutines and operating system threads

## Which mechanisms actually execute PHP in parallel?

### Takeaway
Swoole has two different thread mechanisms. Its ZTS thread runtime runs independent PHP request contexts concurrently; its NTS coroutine thread-context backend uses operating system threads as a cooperative context-switch implementation and hands execution between them.

### Cited Findings
- Research snapshot: upstream `swoole/swoole-src` master commit `67cd7b1e3386245917144589a6aeac638d41a2a7`, committed 2026-11-03. Treat this as development-source evidence, not a claim about every released Swoole build. [Commit](https://github.com/swoole/swoole-src/commit/67cd7b1e3386245917144589a6aeac638d41a2a7)
- The official changelog dates the introduction of ZTS multi-thread support and the `Swoole\Thread` APIs to Swoole 6.0.0, 2024-12-16. [Changelog](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/docs/CHANGELOG.md)
- `--enable-swoole-thread` defines `SW_THREAD`; `--enable-thread-context` defines `SW_USE_THREAD_CONTEXT` and disables the assembly context backend. These are separate configure options. [Build configuration](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/config.m4)
- The private header explicitly rejects `ZTS && SW_USE_THREAD_CONTEXT`, and separately rejects `SW_THREAD && !ZTS`. Consequently the two mechanisms cannot simply be combined in one build. [Compile guards](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/ext-src/php_swoole_private.h)
- In `src/coroutine/thread_context.cc`, `Context::Context` creates `std::thread(Context::context_func, this)`. A global `g_lock` and `current_lock`, plus each context's mutex and `swap_lock_`, perform handoff. `swap_in` releases the target's mutex and waits on the caller's; `swap_out` reverses this. The implementation shares the reactor, timer, buffer stack and async thread state, and does not create a new Zend request per coroutine. [Thread context backend](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/src/coroutine/thread_context.cc)
- The ordinary backend allocates coroutine stacks and switches them using `swapcontext` or `swoole_jump_fcontext`. [Stack context backend](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/src/coroutine/context.cc)
- OpenSwoole's own documentation describes coroutines as concurrency within user space, with multiple processes used to exploit CPU cores. Do not infer Swoole 6's optional Thread API is present in OpenSwoole merely from the common ancestry. [OpenSwoole coroutine documentation](https://openswoole.com/docs/modules/swoole-coroutine)

### Inferences
- Physically placing each coroutine on an OS thread does not establish simultaneous PHP execution: the thread-context backend deliberately parks the previous execution context before the next runs. This is especially important given the user's literal request for coroutines in separate threads.
- Copying this NTS backend into SConcur would substitute mutex handoffs and OS threads for Fiber stack switches; it would not satisfy a goal of parallel CPU-bound PHP code. This inference follows from the handoff implementation and compile guards above.

### Gaps
- No performance comparison between these backends was run. Their throughput, context-switch cost and stack memory footprint must not be guessed.
- No live Fiber migration API was found in these mechanisms. The supported construction paths and thread-local registry below show a different architecture; absence of an API is not a mathematical proof that an entirely different VM could never migrate a continuation.

## How does Swoole isolate PHP contexts and transfer values?

### Takeaway
Swoole starts a script in a fresh PHP thread context. It transfers data through a defined conversion layer and specially managed native shared resources; this does not preserve an arbitrary parent closure, live Fiber, or normal PHP reference graph across threads.

### Cited Findings
- `Swoole\Thread` takes a script filename and variadic arguments. Official documentation says child threads reload PHP files, autoloaders and definitions, and have their own globals and static state. ZTS PHP and the thread build option are required. [Thread documentation](https://github.com/swoole/docs/blob/main/public/en/thread/thread.md)
- In `php_swoole_thread_start`, source initializes TSRM resources (`ts_resource(0)`), refreshes the TSRMLS cache, calls `php_request_startup`, executes the script, calls `php_request_shutdown`, and frees thread resources using `ts_free_thread`. The constructor starts a native thread with the filename and converted argument container. Ordinary object fallback in `ArrayItem::store/fetch` uses serialization/deserialization. [PHP thread runtime and value conversion](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/ext-src/swoole_thread.cc)
- `Coroutine::coroutines`, `current`, counters, callbacks and activation flags are `SW_THREAD_LOCAL`. PHP coroutine configuration, main context, user-yield registry and preemption-interrupt state are also thread-local. [Core coroutine registry](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/include/swoole_coroutine.h), [PHP coroutine state](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/ext-src/swoole_coroutine.cc)
- The data-type documentation distinguishes copied scalar/string values; arrays recursively converted to Map/ArrayList; specially shared Lock/Atomic/Barrier/Queue/Map resources; and regular PHP objects serialized on write and deserialized on read. Normal PDO/Redis connections and several Swoole client/server objects are unsupported. Selected socket resources are duplicated via `dup(fd)` and reconstructed in the receiving VM. Duplicating a descriptor does not create an independent peer connection. [Transfer rules](https://github.com/swoole/docs/blob/main/public/en/thread/transfer.md)
- The thread resource header shows native reference counting, persistent string allocation and a locked native `ZendArray`. [Shared resource representation](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/ext-src/php_swoole_thread.h)
- `Thread\Queue` uses an `std::queue`, mutex and condition variable. Its waiting pop is a blocking native condition-variable wait, not inherently a coroutine-aware await; it has no capacity bound in this implementation. Integrating such a queue into an I/O coroutine scheduler needs care. [Queue implementation](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/ext-src/swoole_thread_queue.cc)
- The higher-level `Swoole\Thread\Pool` is configured with a worker class, autoloader, class definition file and arguments. Workers extend `Thread\Runnable`; this provides another model for executing explicitly defined jobs in pre-existing workers. [Pool documentation](https://github.com/swoole/docs/blob/main/public/en/thread/pool.md)

### Inferences
- The closest useful SConcur analogue is a bounded pool of long-lived ZTS interpreter contexts, each owning its PHP scheduler/Fibers. A job descriptor and owned data enter the target; a new local coroutine begins there. Its result is converted back to the caller's context.
- This provides a weaker but implementable promise than migrating an already suspended Fiber with captured references, object identity and its native call stack. Ordinary PHP objects, service containers, connection handles and closure captures need an explicit transfer contract.
- The old Thread documentation broadly says resource handles cannot be passed, whereas the current transfer page and source provide special socket support. Prefer the precise type-specific rules; do not generalize socket support to all resources.

### Gaps
- No proof was found that arbitrary closures or native PHP Fibers can be passed as jobs between Swoole thread contexts. Serialization fallback is not such proof; ordinary closures/Fibers are not normal serializable job data.
- No comprehensive compatibility guarantee for arbitrary third-party extensions was found. A ZTS-compatible binary is a prerequisite, not evidence that every library's process-global native state can be shared safely.

## What do server modes and operational restrictions imply for SConcur?

### Takeaway
Swoole's threaded server is a distinct server mode with PHP worker threads and local coroutine scheduling. It must be distinguished from native reactor/AIO threads and from process workers; `reuse_port` is a separate socket-binding setting rather than the mechanism making the PHP interpreter parallel.

### Cited Findings
- `Server::create_thread_factory` sets `reactor_num = worker_num`. `ThreadFactory` creates event-worker, task-worker, user-worker and manager threads. `start_worker_threads` registers listening sockets in the master reactor. This is a coordinated threaded server architecture, not one transparent OS thread per request coroutine. [Thread server implementation](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/src/server/thread.cc)
- The PHP server layer starts each worker through `php_swoole_thread_start` using a bootstrap file and converted `init_arguments`; it re-establishes PHP callbacks when the bootstrap executes in the worker. Its constructor only allows creation in the main thread, except when reattaching the existing server in one of that server's worker threads. `dispatch_func` is checked as PROCESS-mode-only. [PHP server integration](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/ext-src/swoole_server.cc)
- An upstream HTTP test runs `SWOOLE_THREAD`, four workers and `SWOOLE_HOOK_ALL`, with coroutine-aware HTTP/file/sleep work. Thus claiming that the thread server categorically cannot use coroutines would be wrong. [Thread server hook test](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/tests/swoole_thread/server/hook_flags.phpt)
- An upstream test specifically asserts that custom `dispatch_func` throws in THREAD and BASE, and is accepted in PROCESS. [Dispatch restriction test](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/tests/swoole_thread/server/dispatch_func.phpt)
- The official settings page describes AIO worker counts and reactor threads separately from worker processes. It defines `enable_reuse_port` as allowing separate server programs to bind the same port; it defaults to false. These native I/O threads alone do not establish concurrent PHP callbacks. [Server settings](https://github.com/swoole/docs/blob/main/public/en/server/setting.md)
- `Swoole\Process` refuses creation when its thread-local async I/O workers are running, showing an explicit fork/thread lifecycle restriction. Thread-mode user-worker handling is a separate special path in that implementation. [Process implementation](https://github.com/swoole/swoole-src/blob/67cd7b1e3386245917144589a6aeac638d41a2a7/ext-src/swoole_process.cc)

### Inferences
- SConcur should select a new thread execution topology explicitly rather than promise that its current fork master and process-global runtime automatically become thread-safe. Coroutine result routing, feature registries, PHP-value construction and preemption must retain ownership by the relevant interpreter thread.
- A blocking queue operation inside a worker's PHP thread still stalls that worker's own coroutines. A thread pool is not a replacement for async integration within each worker.
- Shared address-space failures remain process failures: thread-based PHP parallelism does not offer the fault boundary supplied by separate worker processes. Native memory corruption or a segfault can end the whole host process.

### Gaps
- No blanket `SWOOLE_THREAD`/`enable_reuse_port` incompatibility was established. The options concern different layers; a concrete combination should be validated on the selected Swoole release rather than inferred from older process-mode diagrams.
- No Swoole build or runtime benchmark was executed. Source and upstream regression tests establish architecture and supported paths, not measured speedups or production reliability for SConcur's workload.
