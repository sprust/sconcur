# SConcur feasibility for PHP coroutine execution in threads

## What does the current implementation assume?

### Takeaway

The Rust runtime already runs native asynchronous work in threads, but PHP closures and Fibers execute on one PHP thread. Supporting several PHP execution threads requires explicit interpreter ownership and result routing, not an increased Tokio worker count. This is an architectural change to the extension contract, rather than a transparent optimization of `WaitGroup::add()`.

### Cited Findings

- Baseline inspected: repository after commit `e87d0b60`, extension version `0.18.2`. The README explicitly states NTS-only support and explains that a ZTS rebuild alone would still collide on PHP-generated flow identifiers. The development environment documents PHP 8.4.15 NTS. — [README.md:211](../../../../README.md#L211), [README.md:242](../../../../README.md#L242).
- The build links C glue compiled against the installed PHP headers to a Rust static library. There is no explicit separate ZTS implementation or interpreter initialization in this build script. Do not describe the project as already having a source-level explicit `#ifdef ZTS` refusal: the current support restriction and module ABI are distinct from such a guard. — [ext/build.sh:15](../../../../ext/build.sh#L15).
- Rust `Core` is a process-wide atomic pointer. It owns the Tokio runtime, handler, feature registries, streaming states, logger and telemetry registry. Feature getters call back into this process-wide core. — [ext/src/core.rs:39](../../../../ext/src/core.rs#L39), [ext/src/core.rs:94](../../../../ext/src/core.rs#L94), [ext/src/core.rs:246](../../../../ext/src/core.rs#L246).
- `SCONCUR_RUNTIME_THREADS` raises native Tokio worker parallelism (default one); `SCONCUR_BLOCKING_THREADS` controls the native blocking pool (default 512). Neither executes PHP user code: these are Rust task workers. Raising the first cannot make a PHP CPU loop parallel. — [ext/src/core.rs:167](../../../../ext/src/core.rs#L167), [ext/src/core.rs:212](../../../../ext/src/core.rs#L212).
- One `Handler` holds the bounded result channel for every flow. Its batch buffer is documented as safe because one PHP caller serializes waits. A cloned crossbeam receiver is a competing consumer, not automatic per-interpreter routing. — [ext/src/handler/mod.rs:37](../../../../ext/src/handler/mod.rs#L37), [ext/src/handler/mod.rs:53](../../../../ext/src/handler/mod.rs#L53).
- `WaitGroup` generates keys from PHP class-static counters, `Extension` generates task keys from another static counter, and `Scheduler::spawn()` generates `sp_...` flow names. `spl_object_id()` identifies Fibers in the current PHP object store. Independent PHP request contexts can repeat those identifiers. — [src/WaitGroup.php:21](../../../../src/WaitGroup.php#L21), [src/WaitGroup.php:71](../../../../src/WaitGroup.php#L71), [src/Connection/Extension.php:58](../../../../src/Connection/Extension.php#L58), [src/Scheduler/Scheduler.php:408](../../../../src/Scheduler/Scheduler.php#L408).
- The current scheduler routes a result using owner Fiber ID and awaited task/flow keys and drops unmatched results. It cannot send a result accidentally consumed by interpreter B back to interpreter A. — [src/Scheduler/Scheduler.php:1636](../../../../src/Scheduler/Scheduler.php#L1636).
- The C glue holds mutable static preemption state and a callback `zval`, static result class entries/offsets, and a static cache of value class entries. They are request-dependent, yet currently process-global. Concurrent PHP contexts would race and could reuse another request's invalid class entry. — [ext/sconcur.c:27](../../../../ext/sconcur.c#L27), [ext/sconcur.c:148](../../../../ext/sconcur.c#L148), [ext/sconcur.c:474](../../../../ext/sconcur.c#L474).
- `RINIT` is absent. `RSHUTDOWN` clears the C result/value class caches globally; `MSHUTDOWN` disarms preemption and releases the global callback. These need per-interpreter/per-request initialization and teardown for a threaded embedding. — [ext/sconcur.c:1308](../../../../ext/sconcur.c#L1308).
- `destroy()` disarms the process-wide ticker, destroys the handler, closes SQL pools and replaces the handler. It must not retain that process-global meaning when one of several PHP workers ends. — [ext/src/lib.rs:1013](../../../../ext/src/lib.rs#L1013), [ext/src/core.rs:310](../../../../ext/src/core.rs#L310).
- The present transport is useful for a new thread task API: it copies PHP values into an owned Rust `Value` tree while still on the PHP thread. It rejects closures, enum cases and resources and reconstructs returned objects from class names and public properties. It does not carry executable closure bytecode, captured scope, resources or a live Fiber stack. — [ext/src/lib.rs:182](../../../../ext/src/lib.rs#L182), [ext/src/dto/value.rs:15](../../../../ext/src/dto/value.rs#L15), [ext/src/lib.rs:292](../../../../ext/src/lib.rs#L292).

### Inferences

- A PHP worker context needs at least a context ID and generation, its own scheduler, caches, cancellation scope and delivery queue. Rust identifiers should include that context ownership, whether the runtime is shared or separate. The existing key validation should remain as stale-result protection inside each owner context.
- Simply replacing `static CORE` with `thread_local!` is insufficient: feature tasks run on Tokio threads and call `core::get()` there. They would see a Tokio worker's TLS rather than their originating PHP worker. Pass an explicit owned context/core handle through tasks and registry access, or separate shared native infrastructure from owner-specific state. — Based on the Core getters and native task architecture cited above.
- Sharing a Rust-owned driver pool may be feasible after auditing its APIs, but sharing PHP `Connection`, `Transaction`, `Fiber`, `Closure`, or PSR request objects by raw pointer is not established by that fact. Pool limits, telemetry and shutdown must explicitly distinguish a PHP thread from a process. — Based on Core ownership and value transport above.
- `ObjectIdGenerator` describes its state as process-wide, but implements it with PHP class statics. With separate interpreter contexts the wording/semantics need auditing; independent random seeds can maintain probabilistic uniqueness, while copying an initialized random seed and counter into several contexts could collide. — [src/Features/Mongodb/Bson/ObjectIdGenerator.php:14](../../../../src/Features/Mongodb/Bson/ObjectIdGenerator.php#L14).

### Gaps

- No prototype, ZTS build, memory test or parallel speedup measurement was performed for this research. Extension compatibility under ZTS needs an explicit allowlist and tests, not an assumption from successful compilation.

## Can a running Fiber migrate, and what breaks around interrupts and fork?

### Takeaway

Treat a live PHP Fiber as permanently owned by its PHP interpreter thread. Dispatch a new task to another worker and create its coroutine there. The inspected source provides no general supported operation to transfer an arbitrary suspended Fiber and its object graph between independent Zend contexts.

### Cited Findings

- PHP Fibers provide suspend/resume control flow and retain their execution stacks; the PHP manual does not describe them as OS threads or supply a cross-thread migration API. — [PHP manual: Fibers](https://www.php.net/manual/en/language.fibers.php).
- PHP 8.4 Zend Fiber switching captures/restores VM state and manipulates the current executor globals (`EG(current_fiber_context)`, active Fiber, VM stack and execute data). A Fiber also holds its callable and objects through Zend references. This evidence supports ownership constraints, not transparent transfer to another request context. — [PHP 8.4 zend_fibers.c, especially switch_context/resume/suspend](https://github.com/php/php-src/blob/PHP-8.4/Zend/zend_fibers.c#L436).
- In ZTS, `EG()` and `CG()` resolve through TSRM rather than the process-global executor/compiler structures used in NTS. ZTS separates engine globals; it does not, by itself, define a safe mechanism to move arbitrary user objects between those contexts. — [PHP 8.4 zend_globals_macros.h](https://github.com/php/php-src/blob/PHP-8.4/Zend/zend_globals_macros.h#L28).
- TSRM has per-thread resource storage keyed by thread ID and explicit cleanup for the current thread. A native thread therefore needs engine/request lifecycle setup and cleanup before it can execute PHP, not just an OS thread handle. — [PHP 8.4 TSRM.c](https://github.com/php/php-src/blob/PHP-8.4/TSRM/TSRM.c#L29).
- Our preemption ticker runs on a native thread and calls `sconcur_request_vm_interrupt()`, whose current implementation accesses `EG(vm_interrupt)` on the NTS assumption. Under ZTS, reading `EG()` from the ticker thread would resolve that ticker's engine state, not the worker we intend to interrupt; an uninitialized native ticker may not have an executor context at all. — [ext/sconcur.c:35](../../../../ext/sconcur.c#L35), [ext/src/lib.rs:968](../../../../ext/src/lib.rs#L968), [PHP executor globals macros](https://github.com/php/php-src/blob/PHP-8.4/Zend/zend_globals_macros.h#L38).
- Both the parked-in-wait flag and preemption generation are process-global. Arming one worker currently supersedes another; one worker waiting would suppress interrupts to all. — [ext/src/lib.rs:657](../../../../ext/src/lib.rs#L657).
- The current worker-master fork path refuses when other threads exist. Its tests and comments rely on a fork child inheriting only its calling thread, and the Rust runtime must be rebuilt after fork. Thread-pool startup and worker-master startup cannot be arbitrarily reordered. — [ext/src/process/fork.rs](/home/spp/dev/projects/sconcur/sconcur-php/ext/src/process/fork.rs), [ext/src/process/threads.rs:1](../../../../ext/src/process/threads.rs#L1), [ext/src/core.rs:1](../../../../ext/src/core.rs#L1).

### Inferences

- A threaded design needs an explicit owner registration containing an interrupt target and a lifetime fence. The ticker may atomically request an interrupt on that registered target; only the owning PHP thread may call the callback or touch its Fiber. Shutdown must stop/join or otherwise fence ticker access before freeing executor state.
- Do not attempt `tokio::spawn(async { call_user_function(parent_closure) })`. The task may execute on arbitrary Rust workers lacking a PHP request context, and its captured PHP state remains owned by another context. A mutex around that one call does not repair engine globals, GC and lifetime assumptions.
- Thread cancellation should first cancel queued jobs, native child tasks and cooperative PHP execution. A long monolithic internal PHP call still cannot be safely killed by throwing into another OS thread. A fatal native error/segfault in any thread can end the whole process; retain process boundaries when crash containment is required.
- If using the existing fork master, fork process workers first and start each worker's PHP thread pool afterward. Do not start PHP threads in the master before it forks, nor claim the existing atfork workaround proves arbitrary PHP interpreter state can survive a multi-PHP-thread fork.

### Gaps

- Absolute impossibility of all future Fiber migration techniques is not established. The conclusion is that current supported APIs and inspected SConcur/PHP designs do not provide it; implementing migration would be a separate engine-level project, not a library scheduler feature.

## Which designs are realistic for SConcur, and how should a prototype be judged?

### Takeaway

The realistic PHP-parallel model is a dedicated pool of ZTS PHP execution threads, each with a bootstrapped interpreter and thread-local coroutine scheduler. It should be exposed through a distinct task submission API. A lower-risk alternative keeps PHP NTS and offloads selected expensive operations as native Rust features; that does not execute arbitrary PHP code in parallel.

### Cited Findings

- The existing feature system already suspends one PHP coroutine while Rust performs native work and returns an owned value tree. This is the integration point for either native CPU offloads or a completion notification from a separately initialized PHP worker. — [docs/architecture.md:8](../../../../docs/architecture.md#L8), [ext/src/dto/value.rs:15](../../../../ext/src/dto/value.rs#L15).
- The present scheduler already validates completion ownership, has coroutine deadlines and shutdown unwinding. These provide useful local-worker mechanisms, but their scope would need to be an interpreter rather than the whole process. — [src/Scheduler/Scheduler.php:1636](../../../../src/Scheduler/Scheduler.php#L1636), [docs/coroutine-timeout.md](/home/spp/dev/projects/sconcur/sconcur-php/docs/coroutine-timeout.md).
- PHP-side `WaitGroup::add()` runs a closure immediately up to its first suspension and inherits current context. A remote thread task with copied input and another bootstrap has different observable semantics. — [src/WaitGroup.php:92](../../../../src/WaitGroup.php#L92), [docs/coroutine-context.md](/home/spp/dev/projects/sconcur/sconcur-php/docs/coroutine-context.md).

### Inferences

1. **Native CPU feature pool, NTS retained.** Implement expensive known operations in Rust and use the existing feature suspension/result model. This avoids PHP ZTS and VM embedding and can genuinely release the PHP thread, but cannot run application PHP closures. Bound CPU concurrency separately from Tokio's general blocking pool so CPU saturation does not starve file I/O or DNS. Compare with the existing process pool for throughput and mixed-workload p99.
2. **ZTS PHP task pool, explicit data boundary.** Proposed semantics: submit bootstrap/entry file plus named entry point and value arguments; worker loads its own classes/container, creates a new local Fiber, executes it, converts result/error into an owned Rust message, and wakes the submitter's existing coroutine. v1 should restrict transfers to scalars/arrays, with explicit supported DTOs later. Reject resource handles, live transactions, connection DTOs, closures and Fibers; object reconstruction without a constructor is not a general cross-interpreter object-sharing contract. This is a new API such as `ThreadPool`, rather than silently changing `WaitGroup::add()`.
3. **Partitioned Rust contexts on a shared native runtime.** Prefer explicit `Arc<ExecutionContext>` ownership for handler, result queue, state registry, cancellation and preemption, with one process-shared Tokio runtime. Shared driver pools are optional after audit; isolate them initially if necessary. An alternative with a whole Core/runtime per PHP thread is easier to reason about but multiplies native worker threads, pool sizes and telemetry loops. Neither variant is achieved by naive TLS replacement because feature futures resume on Tokio threads.
4. **Whole-server threaded workers.** Each ZTS PHP thread boots its own server and scheduler and handles many local Fibers, conceptually replacing process workers with isolated interpreters. This may reduce process overhead, but loses process crash isolation and does not share ordinary PHP application state. Keep the existing fork pool as the baseline; shared sockets, OS resources and database pool budgets require a separate audit.

Suggested prototype gates (design recommendations, not completed measurements):

- Prove concurrent PHP execution on two cores using a CPU-heavy PHP workload whose main thread continues servicing a short timer; show both execution overlap and wall-time improvement relative to serial execution.
- Record the OS thread/context identity at task entry and after every suspension, result delivery and preemption. Require a Fiber to stay on its owning PHP execution thread throughout its lifetime; no Zend pointers may appear in cross-worker task messages.
- Prove two worker schedulers can each submit nested SConcur operations without ID collision, stolen completions, cross-worker cancellation, or one worker's teardown destroying sibling work.
- Exercise repeated worker/request initialization and teardown, autoload, exception/error handlers, output buffers, arbitrary task errors, `exit`, request bailout and OOM; define which failures can recycle one interpreter and which end a process. Validate with sanitizers/debug PHP and long memory/descriptor soaks.
- Test timed-out queued/running work, a non-preemptible internal call, pool shutdown while work is queued, and no use-after-free from preemption after a thread/request ends.
- Compare native offload, PHP thread pool and existing process pool at equal cores and useful completed work: CPU throughput, mixed I/O+CPU p50/p99, PHP/bootstrap cost, per-worker PSS/RSS, transfer cost at 1 KiB/64 KiB/1 MiB, database connection totals, and oversubscription. No speedup or memory saving should be promised before these measurements.

Minimal PoC proposal: a separately built experimental ZTS executable/extension configuration, two dedicated PHP worker threads, one known bootstrap file, one named pure PHP CPU function and scalar/array inputs/results. Start with one task at a time per worker and no shared PHP objects, arbitrary closures, server integration, live Fiber migration or production preemption. After demonstrating real CPU overlap and safe request teardown, add one local Fiber per worker executing `Sleeper` plus a native data return, then test collision-free routing and cancellation. Test a byte-preserving round trip (including null bytes and empty/numeric keys) independently of computation. These are research success gates; no PoC was implemented or authorized as part of this report.

The NTS-native CPU route is consistent with the existing roadmap's planned `Std` password operations: `passwordHash`/`passwordVerify` can be performed outside the PHP thread as native Rust work, while the caller remains an ordinary SConcur coroutine. It is an alternative experiment with much smaller Zend scope and must not be called parallel PHP execution. — [README.md:343](../../../../README.md#L343).

### Gaps

- Exact bootstrap and SAPI lifecycle should be borrowed from a proven embedding after reviewing Swoole/ext-parallel/FrankenPHP sources (covered by other researchers). ZTS is necessary for the recommended in-process PHP pool but not sufficient evidence of extension safety.
- Whether to share native driver pools, require explicit functions/files rather than copied closures, and choose one persistent request per thread or a request per task remain API/lifecycle decisions. These should be fixed before implementing worker execution.
