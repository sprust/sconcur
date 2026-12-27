English | [Русский](fork-group.ru.md)

# ForkGroup

`SConcur\ForkGroup` runs each closure in a new process, with a limit on live
children. Use it for PHP CPU work. Each child inherits the closure at launch;
closures created after the group was created work too. No closure serializer,
ZTS build, ext-pcntl or ext-posix is required.

```php
use SConcur\ForkGroup;
use SConcur\Features\Sleeper\Sleeper;

$group = ForkGroup::create(
    maxConcurrency: 2,
);

foreach ([10, 20, 30] as $value) {
    $group->add(
        callback: static function () use ($value): int {
            // This coroutine has its own process and SConcur runtime.
            Sleeper::usleep(microseconds: 1_000);

            return $value * $value;
        },
        timeoutMs: 5_000,
    );
}

foreach ($group->iterate() as $key => $result) {
    echo "$key: $result\n";
}
```

## Execution

`add()` queues a closure and returns its result key. `iterate()`, `waitResults()`
and `waitAll()` launch the tasks. The latter two return a keyed result array and
a completed-task count respectively. Results become available as processes
finish; their order is unspecified. New closures may be added while iterating.
A group has one iterator and closes after iteration or `stop()`.

The parent must remain single-threaded, outside a Fiber, without an initialized
SConcur runtime and no live SConcur coroutines. Creation and every fork enforce these
conditions.
Even after `Extension::destroy()`, a process that initialized the runtime cannot
fork. Do asynchronous I/O inside the children. A child executes its closure in
a local `WaitGroup`; nested groups and SConcur features work there.

The parent drives polling, output forwarding and deadlines. While a consumer is
processing a yielded value, supervision pauses until iteration resumes. Keep
that work short. This API cannot offload work from an already running server
coroutine; it coordinates separate jobs from the main script.

## Values and resources

Captured objects, `$this`, ordinary closures and references are inherited through
fork. Changes in a child do not update the parent. For a queued task, the snapshot
is taken when a slot opens, not at `add()`. Avoid mutating captured references if
that distinction matters.

Return values may contain null, booleans, numbers, binary strings and arrays up
to 64 levels deep. Objects, resources and recursive arrays are rejected. Only
results are serialized between PHP processes; the closure is inherited. Results
use a dedicated pipe; stdout and stderr are forwarded separately, with possible
interleaving between children.

Application descriptors above stderr are neutralized in children, as in the
[worker master](worker-master.md). Open files and connections inside the closure.
Inherited objects' destructors are suppressed. Successful tasks leave through
`ProcessControl::exit()` and do not run inherited shutdown callbacks or a normal
PHP request shutdown; do not depend on those for task cleanup. Use `finally`
inside the callback for normal completion and exceptions.

| Option | Default | Meaning |
| --- | --- | --- |
| `maxConcurrency` | `2` | Maximum live child processes; at least 1 |
| `maxResultBytes` | `16777216` | Maximum serialized result envelope per task; 1024 bytes to 1 GiB |
| `timeoutMs` on `add()` | `0` | Wall-clock allowance from process launch; 0 disables it |

`maxResultBytes` bounds the received envelope, not the child's heap: producing
and serializing a value allocates it before its size can be checked. Queued
closures and results collected by `waitResults()` also occupy parent memory.

## Failures and stopping

A thrown exception, unsuccessful exit, signal, missing result, excessive result
or elapsed deadline raises `SConcur\Exceptions\Fork\ForkTaskException`. It carries
`taskKey`; a caught child exception also supplies `remoteClass`, `remoteTrace`
and its message. The remote exception is described as data, not reconstructed as
an exception object. `exit(0)` without returning a result is also a failure.

Failure cancels pending tasks, kills remaining children and reaps them. `stop()`
does the same explicitly. SIGKILL can interrupt CPU loops and blocked code;
**forced cancellation does not run the child's `finally` blocks**. Processes
started by a callback are the application's responsibility; only direct task
children belong to the group.

An inline `foreach ($group->iterate() ...)` releases its iterator on `break`,
which stops the group. If you retain the generator separately, call `stop()` or
release that generator in `finally`. Group destruction also stops its children.
