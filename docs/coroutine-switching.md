English | [Русский](coroutine-switching.ru.md)

# Coroutine switching: `Scheduler::switch()` and automatic preemption

The PHP thread is one, and coroutines (closures run in their own PHP Fibers) switch
cooperatively — normally at feature calls, where a fiber suspends while the extension
does the I/O. CPU-bound code has no such
points: a handler busy with computation blocks every other coroutine of its
process until it finishes. Switching addresses that in two forms:
`Scheduler::switch()` — an explicit switch point you put into your own hot loops
— and automatic preemption, where the extension interrupts the VM on a timer and
performs the same switch for you (off by default; the long-lived workers turn it on
with one option).

Switching is a latency tool, not a throughput tool. The total CPU work does not
change and the PHP thread stays single: a heavy handler still takes its
milliseconds. What changes is who waits for it — without switching, one
CPU-bound request freezes every other request the process is serving for its
whole runtime; with switching their delay is bounded by the quantum. Throughput
for CPU-bound load still comes from the per-core process pool, so the
[positioning verdict](positioning.md#is-sconcur-for-you) stands.

## `Scheduler::switch()` — the explicit switch point

```php
use SConcur\Scheduler\Scheduler;

$scheduler = Scheduler::get();

foreach ($rows as $row) {
    $scheduler->switch();

    heavyTransform($row);
}
```

`switch(int $quantumMs = 5): bool` parks the current coroutine and lets everything
that is ready make progress — delivered results resume their coroutines, the server
loop keeps accepting requests — then resumes it and returns `true`.

The call is designed to sit inside a hot loop, so almost every invocation is a
cheap no-op (`false`) costing one `hrtime()` comparison: outside a fiber (the
synchronous path) or from a fiber the scheduler does not track, and while the
quantum has not elapsed. The first call only starts the quantum; a later call
yields once the coroutine has run for `$quantumMs` since it was last resumed, and
time spent parked does not count against the next quantum, so identical CPU loops
share the thread evenly. `quantumMs <= 0` forces a yield on every call (explicit
switch points, tests).

Mechanics: the coroutine suspends with a `PendingSwitchDto` marker, and the
scheduler appends it to a FIFO queue of parked coroutines — those waiting for
the thread rather than for a result. Ready results always take priority — a
parked coroutine is resumed only when nothing is deliverable right now. Two CPU
loops therefore take turns, and I/O completions are never delayed by parked
CPU-bound coroutines.

## Automatic preemption

The long-lived workers — the three servers (`HttpServer`, `SocketServer`, `WsServer`)
and the [AMQP queue consumer](amqp.md#a-supervised-consumer) — can arm automatic
preemption while they run, so even code that never calls `switch()`, third-party
libraries included, cannot freeze the process. It is off by default: with it on, a
neighbour can run between any two statements of a handler, and some PHP state that
handlers read as their own is shared by the whole process — see
[process-wide state](#process-wide-state). How it works:

1. On startup the extension hooks the engine's interrupt entry point
   (`zend_interrupt_function`) and calls the previous handler first, so a pcntl
   signal is dispatched before the coroutine is parked, not after it is resumed.
2. A running worker arms a timer inside the extension; every quantum the timer
   atomically requests a VM interrupt (`EG(vm_interrupt)`), which the engine
   notices at the next opcode boundary — function calls, loop back-edges, and the
   same checks opcache JIT inserts into compiled loops.
3. The extension's handler, called on the PHP thread, invokes `Scheduler::preempt()`,
   which force-parks the running coroutine exactly like a `switch()` with the
   quantum elapsed. It skips the states listed under
   [Safety guards](#safety-guards). When the work ends the timer is disarmed.
4. While the PHP thread is parked inside a blocking wait call (an idle server
   waiting for the next request), the timer requests no interrupts: no PHP code
   is running, so one could not be serviced anyway. An idle worker takes no VM
   interrupts; the timer thread itself still wakes every quantum.

```mermaid
flowchart TB
    Timer["timer thread in the extension (every quantum)"] -->|"EG(vm_interrupt) = true"| Engine["Zend VM (next opcode boundary)"]
    Engine -->|"zend_interrupt_function"| Preempt["Scheduler::preempt() — park the running coroutine"]
    Preempt -->|"Fiber::suspend(PendingSwitchDto)"| Queue["switched queue (FIFO)"]
    Scheduler["Scheduler loop (results first, then the queue)"] -->|"resumeNextSwitched"| Queue
```

Configuration is the `preemptionQuantumMs` option (default `0`, which leaves preemption
off), carried by all four and overridable like any other launch option:

```php
$server = new HttpServer(
    serverRequestFactory: $requestFactory,
    responseFactory: $responseFactory,
    preemptionQuantumMs: 5,
);
```

```console
php server.php --preemptionQuantumMs=5   # enable preemption for this worker
```

CLI scripts and library code outside those workers never arm the timer, so there
`Scheduler::switch()` is the only switch point — unless the same timer is armed
manually:

```php
Scheduler::get()->enablePreemption();   // quantum 5 ms by default

try {
    // CPU-bound coroutines are preemptible here even without switch() calls
} finally {
    Scheduler::get()->disablePreemption();
}
```

`enablePreemption(int $quantumMs = 5)` registers `Scheduler::preempt()` with
the extension's interrupt timer — the same wiring the servers use, with the same
guards. Re-enabling replaces the previous timer. Passing `quantumMs <= 0` throws
`Error`, and arming preemption is refused inside a `WorkerMaster` process (where
the extension blocks runtime threads so `fork()` stays safe). Always disable in
`finally`; the extension also disarms the timer automatically on PHP request
shutdown (`RSHUTDOWN`, e.g. under PHP-FPM) and when the runtime is destroyed.

Preemption is also what lets a [coroutine timeout](coroutine-timeout.md) reach code
that never suspends: the deadline is delivered from the same hook, so without the
timer armed a CPU-bound coroutine is only unwound at its next wait.

## The cost under load

Preemption lets cheap requests overtake, and the heavy ones pay for it: a
CPU-bound handler's own latency grows roughly by the number of such handlers the
worker is serving at the same time. On a single thread that is arithmetic, not a
setting.

Measured on 8 workers and 256 connections, with 90% of requests hitting an empty
endpoint and 10% a handler worth ~43 ms of CPU:

| `preemptionQuantumMs` | p50 | p90 | p99 |
| ---: | ---: | ---: | ---: |
| 5 | 16.7 ms | 1.94 s | 2.75 s |
| 20 | 40.3 ms | 1.94 s | 2.95 s |
| 50 | 81.1 ms | 2.00 s | 3.79 s |
| 100 | 86.3 ms | 3.22 s | 6.46 s |
| 0 (off, default) | 215.5 ms | 367.5 ms | 571.3 ms |

Nothing but switching preemption off moves the tail: with any quantum the
coroutines interleave and all of them stretch at once, without it they run to
completion in turn. An intermediate quantum only costs p50 and makes p99 worse, so
once preemption is on there is usually no reason to pick anything but 5 ms.

The other setting is the HTTP server's `maxConcurrency`, which bounds not the
quantum but the number of handlers served at once — that is, how many of them
share the thread. Measured with a 5 ms quantum:

| `maxConcurrency` | p50 | p90 | p99 |
| ---: | ---: | ---: | ---: |
| 0 (no limit) | 16.7 ms | 1.94 s | 2.75 s |
| 16 | 154.6 ms | 983.0 ms | 1.73 s |
| 8 | 254.9 ms | 572.3 ms | 1.08 s |
| 4 | 266.4 ms | 481.1 ms | 620.4 ms |

Both settings move along one curve: a low p50 for the cheap requests and a short
tail for the heavy ones are not available together. Pick the end that matches
your workload. The defaults sit at the far end of the first table: the heavy
handlers run to completion in turn, and the cheap requests wait behind them.

Two things move the curve itself rather than the point on it: more processes in
the pool, and keeping heavy computation out of the handler.

## Safety guards

The interrupt handler refuses to park a coroutine in states where an invisible
switch would corrupt engine or scheduler bookkeeping:

- where the engine forbids a fiber switch (`zend_fiber_switch_blocked()`), a pcntl
  signal handler among them — parking there would throw out of the handler before
  it finished, and a SIGTERM handler cut short that way loses the stop;
- while an autoload is in progress (`EG(in_autoload)` non-empty) — parking there
  would make every other coroutine requesting the same class fail with "class
  not found";
- while an exception is propagating (`EG(exception)` set) or the execution timeout
  fired;
- inside a suspend transition — between announcing a suspend (registering a
  nested-group waiter, handing a task to the scheduler) and the `Fiber::suspend`
  itself, where parking would desynchronize result routing;
- re-entrantly on the same fiber or main thread — the interrupt handler tracks
  in-flight interrupts per fiber/main context (so suspending into another coroutine
  still allows that coroutine to be preempted cleanly) and copies the callback
  locally before invoking it so concurrent `disablePreemption()` cannot invalidate
  the active call;
- outside tracked coroutines: the scheduler loop and synchronous code are never
  parked.

## Semantics to be aware of

With preemption on, switch points become invisible: code that assumed nothing runs
between two statements — a non-atomic read-modify-write of a static or a shared
array — can now interleave with other handlers, exactly as it already could across
any feature call. Handlers that need such sections atomic should avoid feature
calls and `switch()` inside them, or run the worker with
`preemptionQuantumMs: 0`.

Single monolithic internal calls stay non-preemptible either way — a `preg_match`
on a huge subject, a `json_decode` of a huge blob — because they run between opcode
boundaries. The quantum bounds the delay between opcodes, not inside one internal
call.

### Process-wide state

The same applies to state PHP keeps per process rather than per coroutine. A
function that reports the outcome of the previous call through such state is
correct only if nothing runs between the two calls:

```php
$data = json_decode($body);

if (json_last_error() !== JSON_ERROR_NONE) {   // may be a neighbour's result
    // ...
}
```

The engine checks for a pending interrupt right after an internal function returns,
and a long call is exactly where the timer fires. So a preemption between
`json_decode()` and `json_last_error()` is the likely case, not a rare one, and a
shorter quantum makes it more likely still. A single coroutine with preemption
armed is not affected: the scheduler itself does not touch this state.

| State | What reads it | Safe form |
| --- | --- | --- |
| JSON error | `json_last_error()`, `json_last_error_msg()` | `JSON_THROW_ON_ERROR` |
| PCRE error | `preg_last_error()`, `preg_last_error_msg()` | check the return value of the `preg_*` call (`false`/`null` on error) |
| last PHP error | `error_get_last()`, `error_clear_last()` | check the return value; the message is not reliable |
| date parse errors | `DateTime::getLastErrors()`, `date_get_last_errors()` | check `createFromFormat()` for `false`, or construct and catch `DateMalformedStringException` |
| libxml errors | `libxml_get_errors()`, `libxml_get_last_error()`, `libxml_use_internal_errors()` | none |
| OpenSSL error queue | `openssl_error_string()` | none |
| output buffers | `ob_start()` … `ob_get_clean()` | none |
| error and exception handlers | `set_error_handler()`/`restore_error_handler()`, `set_exception_handler()`/`restore_exception_handler()` | none |

The last two do the most damage. Output buffers are one stack for the process: a
neighbour's `echo` lands in whatever buffer is on top, so a template rendered
through `ob_start()` (plain PHP templates, Blade, Twig) can end up with the output
of another request in it. Handlers are one stack too: a warning raised by a
neighbour goes to a handler set by someone else, and two interleaved
`set`/`restore` pairs pop each other's handler.

The `@` operator does not leak: a neighbour running while a coroutine is inside
`@call()` still sees its own `error_reporting()`.

Turn preemption on only for a worker whose handlers and their libraries do not rely
on the state above.

## See also

- [HTTP server](http-server.md), [Socket server](socket-server.md),
  [WebSocket server](websocket-server.md), [AMQP](amqp.md#a-supervised-consumer) — the
  workers arming preemption.
- [Architecture](architecture.md) — the scheduler, fibers and flows.
- [Positioning](positioning.md#is-sconcur-for-you) — the CPU-bound verdict this
  feature softens (latency, not throughput).
