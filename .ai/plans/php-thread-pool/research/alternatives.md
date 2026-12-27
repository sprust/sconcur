# PHP execution threads beyond Swoole

Research date: 2026-11-04. Research only; no implementation or benchmark. Mutable documentation was checked alongside upstream source pinned to the revisions below. Source revisions are not assertions about published release support.

## What does ext-parallel actually execute and transfer?

### Takeaway

`parallel\Runtime` owns a PHP interpreter thread with its own bootstrap and task queue. It is a useful precedent for launching independent work, not for migrating a suspended Fiber or sharing its live PHP object graph. [Runtime manual](https://www.php.net/manual/en/class.parallel-runtime.php)

### Cited Findings

- Each Runtime creates one thread on construction, executes queued tasks FIFO, and can be reused. The new runtime does not inherit the creator's loaded user classes, functions, or autoloader; a bootstrap can load an autoloader. OPcache-preloaded code is a separate supported mechanism. Destruction waits for scheduled tasks. [Runtime manual](https://www.php.net/manual/en/class.parallel-runtime.php)
- PHP must be built with ZTS; this is a build-time choice, not an extension option that can turn an NTS interpreter thread-safe at runtime. [Installation manual](https://www.php.net/manual/en/parallel.setup.php)
- `Runtime::run(Closure, array)` has explicit restrictions: the task cannot accept or return by reference, use by-reference captures, contain `yield`, or declare named functions/classes. Included files have a different restriction boundary. Arguments cannot generally carry references, resources or custom-layout internal objects; the manual documents a file-stream descriptor exception. This is restricted task transfer, rather than arbitrary PHP code and state transfer. [Execution manual](https://www.php.net/manual/en/parallel-runtime.run.php)
- Channels can be bounded or unbuffered. Sends/receives can block according to capacity. Sending a Closure does not make its static scope shared between receiving runtimes. [Channel manual](https://www.php.net/manual/en/class.parallel-channel.php)
- `Future::cancel()` can interrupt a running task but cannot interrupt an internal function already executing. `Runtime::kill()` documents the same internal-call limitation. [Cancel manual](https://www.php.net/manual/en/parallel-future.cancel.php), [Kill manual](https://www.php.net/manual/en/parallel-runtime.kill.php)
- Upstream `develop` was resolved to `4edfdc2e40070b1d3ea41a92541e9fadf29725c2`, committed 2026-11-02. Its scheduler initializes TLS using `ts_resource(0)` and `TSRMLS_CACHE_UPDATE()`, starts a PHP request, and keeps the runtime context/future in TSRM TLS. Cancellation sets the worker's `vm_interrupt`; the interrupt handler calls `zend_bailout()` when a killed/cancelled flag is observed. This is not a PHP exception-based unwind contract. [Pinned scheduler source](https://github.com/krakjoe/parallel/blob/4edfdc2e40070b1d3ea41a92541e9fadf29725c2/src/scheduler.c#L182), [Cancellation/interrupt source](https://github.com/krakjoe/parallel/blob/4edfdc2e40070b1d3ea41a92541e9fadf29725c2/src/scheduler.c#L776)
- `src/copy.c` has explicit zval, object, function and persistent/request memory copying routines, including `php_parallel_copy_function`. Accepting Closures therefore entails engine-level copying/validation logic, rather than passing a `zend_object*` to another thread. [Pinned copy implementation](https://github.com/krakjoe/parallel/blob/4edfdc2e40070b1d3ea41a92541e9fadf29725c2/src/copy.c)

### Inferences

- A first SConcur prototype should prefer a bootstrapped named task plus a value input/output envelope. It can avoid implementing parallel's Closure copier initially. This is a design recommendation based on the documented transfer restrictions and copier, not a parallel API limitation on named tasks. [Execution manual](https://www.php.net/manual/en/parallel-runtime.run.php), [Copy implementation](https://github.com/krakjoe/parallel/blob/4edfdc2e40070b1d3ea41a92541e9fadf29725c2/src/copy.c)
- A worker thread may create and run its own Fibers; this does not imply that the caller's suspended Fiber can be transferred there. PHP's Fiber RFC explicitly lists parallel using Fibers inside threads. [Fiber RFC](https://wiki.php.net/rfc/fibers#are_fibers_compatible_with_extensions_including_xdebug)
- Cancellation semantics need an explicit SConcur decision. Copying parallel's bailout mechanism would not establish SConcur's existing promise that coroutine `finally` cleanup runs; that guarantee must be implemented and tested separately. [Parallel interrupt implementation](https://github.com/krakjoe/parallel/blob/4edfdc2e40070b1d3ea41a92541e9fadf29725c2/src/scheduler.c#L815)

### Gaps

- No ZTS build of SConcur was produced, and coexistence of its VM interrupt hook with parallel was not tested.
- No cost of task/Closure copying, bootstrap, warm pool dispatch or Future polling was measured. An extension-integration option must avoid blocking the caller's PHP scheduler while waiting for a Future or Channel.

## What does FrankenPHP demonstrate about thread workers?

### Takeaway

FrankenPHP demonstrates a maintained server architecture with dedicated POSIX PHP threads and a thread lifecycle controlled by the host. A persistent worker is a script handling multiple requests on its thread; it is not a single PHP interpreter transparently scheduling live callbacks across cores. [Official internals](https://frankenphp.dev/docs/internals/)

### Cited Findings

- Official internals describe the Go layer controlling thread management and routing, the C layer controlling SAPI execution/lifecycle, and PHP execution on real POSIX threads because of ZTS. Regular threads execute request scripts; worker threads keep a script alive around a `frankenphp_handle_request()` loop. [Internals](https://frankenphp.dev/docs/internals/)
- Upstream `main` was resolved to `ec28ced97a66257eb71abd2f77b96414faadcd6d`, committed 2026-11-04. The C source initializes per-thread PHP globals with `ts_resource(0)` and invokes `php_request_startup()`. It launches PHP main/worker threads with `pthread_create`. This is explicit interpreter embedding/lifecycle machinery. [Pinned C lifecycle source](https://github.com/php/frankenphp/blob/ec28ced97a66257eb71abd2f77b96414faadcd6d/frankenphp.c#L1771), [Thread creation](https://github.com/php/frankenphp/blob/ec28ced97a66257eb71abd2f77b96414faadcd6d/frankenphp.c#L2028)
- Worker-mode state persists for later requests handled by that same thread. Request-related state is reset selectively; ordinary statics, globals and object state can persist. The documentation specifically warns that `umask()` and `setlocale()` affect the whole process and concurrent requests, not only the worker thread. [Worker state persistence](https://frankenphp.dev/docs/worker/#state-persistence)
- Thread safety extends beyond the Zend engine: the known-issues page lists incompatible or problematic extensions, including non-thread-safe ones. It also documents a whole-server failure case for PHP hard-memory-limit termination, contrasting this with losing one PHP-FPM child. These are version-specific documented behaviors, not proof that every fatal PHP error kills every thread. [Known issues](https://frankenphp.dev/docs/known-issues/)

### Inferences

- A persistent pool with one bootstrap per PHP thread is a viable conceptual model for SConcur. To add coroutines, bootstrap a local SConcur scheduler inside each thread; do not interpret FrankenPHP's host goroutine scheduling as evidence of PHP Fiber migration. [Internals](https://frankenphp.dev/docs/internals/), [PHP Fiber RFC](https://wiki.php.net/rfc/fibers#how_do_various_fibers_access_the_same_memory)
- Sharing one address space changes the failure boundary. A thread-worker design must retain an external process supervisor and compare the operational cost against the existing process pool, rather than assuming it replaces process isolation. [Known issues](https://frankenphp.dev/docs/known-issues/)
- Avoid copying documented default thread-count formulas into a design: the live worker and performance pages describe evolving configuration accounting. The stable architectural evidence is dedicated PHP threads plus persistent scripts, not a particular default count. [Worker documentation](https://frankenphp.dev/docs/worker/), [Performance documentation](https://github.com/php/frankenphp/blob/main/docs/performance.md)

### Gaps

- No claim is made that current SConcur can load in FrankenPHP; SConcur's NTS assumptions require their own audit.
- No comparison of actual per-thread memory, startup cost, or throughput against SConcur's preloaded/forked workers was made.

## What do Zend Fibers and pthreads descendants imply for a safe design?

### Takeaway

The practical design is a pool of isolated PHP interpreters, each keeping its own Fibers, and explicit cross-thread data exchange. Sharing arbitrary PHP arrays/objects or resuming a live Fiber on another thread is not a capability supplied by ZTS. [PocketMine technical explanation](https://doc.pmmp.io/en/rtfd/developers/threading-in-php-wtf.html), [Fiber RFC](https://wiki.php.net/rfc/fibers#how_do_various_fibers_access_the_same_memory)

### Cited Findings

- The Fiber RFC states that Fibers exist within one thread and only one runs at a time there. It separately confirms using Fibers inside parallel threads. This supports multiple independent groups of Fibers, not a shared object heap concurrently executing the same Fiber objects. [Fiber RFC](https://wiki.php.net/rfc/fibers)
- PHP's 8.4 branch was resolved to `85cf3ac22f783b6cd9ee4ac611e3ed04ca74415c`, committed 2026-11-04. Its Fiber implementation captures/restores VM execution state and installs main/current Fiber contexts in executor globals. The implementation includes C and VM stack pointers; moving a stack alone would omit the surrounding interpreter state and ownership. [Pinned Zend Fiber source](https://github.com/php/php-src/blob/85cf3ac22f783b6cd9ee4ac611e3ed04ca74415c/Zend/zend_fibers.c)
- PocketMine's author-maintained technical guide explains that PHP complex structures and their reference counts are not general thread-safe shared objects; it distinguishes independent ZTS contexts from a shared user heap and identifies copying classes/functions/data as a substantial extension burden. Treat its pessimistic performance conclusions as that project's experience, not a universal benchmark. [Technical guide](https://doc.pmmp.io/en/rtfd/developers/threading-in-php-wtf.html)
- pmmpthread is a fork of abandoned pthreads, with explicit thread-safe object facilities, OPcache integration and a CLI/ZTS requirement. Its maintainers cite parallel's object-copying restrictions as unsuitable for their own workload. [pmmpthread README](https://github.com/pmmp/ext-pmmpthread/blob/13673b241ceef33bf0ad6902562999a253a9023a/README.md)
- The pmmpthread repository is currently marked archived by its owner on 2026-08-08. It is a useful design precedent, not a supported dependency recommendation for new SConcur work. [Repository archive notice](https://github.com/pmmp/ext-pmmpthread)

### Inferences

- Do not promise `WaitGroup::add($arbitraryExistingClosure)` executing unchanged on another core. A new parallel-task API should state its bootstrap, data-copy, resource/connection, error and cancellation boundaries. Any shared-state API must be an explicit native thread-safe abstraction. [Parallel restrictions](https://www.php.net/manual/en/parallel-runtime.run.php), [pmmpthread design](https://github.com/pmmp/ext-pmmpthread/blob/13673b241ceef33bf0ad6902562999a253a9023a/README.md)
- A dedicated OS thread should own a PHP interpreter and its scheduler for the lifetime of a job/coroutine. Rust async jobs can supply I/O for it, but dispatching PHP execution onto arbitrary Tokio workers does not provide a stable TSRM/request context or legal object ownership. This is an architectural inference from the pinned parallel, FrankenPHP and Zend implementations, not a proof that every possible custom PHP-core redesign is impossible. [Parallel lifecycle](https://github.com/krakjoe/parallel/blob/4edfdc2e40070b1d3ea41a92541e9fadf29725c2/src/scheduler.c#L182), [FrankenPHP lifecycle](https://github.com/php/frankenphp/blob/ec28ced97a66257eb71abd2f77b96414faadcd6d/frankenphp.c#L1771), [Zend Fiber implementation](https://github.com/php/php-src/blob/85cf3ac22f783b6cd9ee4ac611e3ed04ca74415c/Zend/zend_fibers.c)
- Benchmarks should distinguish warm PHP CPU tasks with small envelopes, large transferred payloads, cold/bootstrap cost, native blocking calls, and pure I/O. ZTS overhead and cross-thread copying cannot be assigned a credible fixed percentage without testing this project. [Parallel copying implementation](https://github.com/krakjoe/parallel/blob/4edfdc2e40070b1d3ea41a92541e9fadf29725c2/src/copy.c), [PocketMine account](https://doc.pmmp.io/en/rtfd/developers/threading-in-php-wtf.html)

### Gaps

- This research found no supported Zend/PHP API for migrating an already-started Fiber across interpreter threads. The conclusion is a statement about the inspected supported model, not an assertion that a custom Zend fork is mathematically impossible.
- Whether to keep a process-wide Rust I/O core and add thread-routed result queues, or to allocate a separate core per PHP thread, depends on the SConcur audit conducted in the companion notes.
- PHP's true_async and async_scheduler_abi RFC pages surfaced in search; their status and actual releases were not evaluated here, and they must not be represented as current migration support.
