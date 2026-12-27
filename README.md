English | [Русский](README.ru.md)

# SConcur

> ⚠️ Experimental project, not for production. Yet another attempt to make
> PHP asynchronous, but without a hand-written C extension — with one written in
> Rust.

A concurrency library for PHP on top of a custom Rust extension. The PHP side
(a Fiber) suspends while the extension runs the task (MongoDB operations, sleep,
and so on) concurrently on an async runtime. Nothing is serialized between the
two: the extension reads a task's parameters off the PHP array it is given and
builds the PHP values of the result itself.

## Contents

- [Numbers against RoadRunner and Swoole](#numbers-against-roadrunner-and-swoole)
- [Idea](#idea)
- [Example](#example)
- [What it replaces](#what-it-replaces)
- [How it works](#how-it-works)
- [Why an extension, and why Rust](#why-an-extension-and-why-rust)
- [Use and limitations](#use-and-limitations)
- [Tested versions](#tested-versions)
- [Documentation](#documentation)
- [Build](#build)
- [echo test](#echo-test)
- [Roadmap](#roadmap)

## Numbers against RoadRunner and Swoole

The same demo application on the same machine: `wrk` 4 threads / 256 connections
/ 20 s, database data on disk. Each row gives the worker count per server; `/db`
and `/db-rw` are the 8-worker rung of the worker-count ladder, where the load
generator does not yet share cores with the servers:

| Request | SConcur | RoadRunner | Swoole |
| --- | ---: | ---: | ---: |
| empty response (12 workers) | ≈248 300 rps, p50 0.84 ms | ≈52 000 rps, p50 4.7 ms | ≈490 500 rps, p50 0.25 ms |
| point SELECT by id, `/db` (8 workers) | 51 656 rps, p50 4.6 ms | 27 452 rps, p50 8.9 ms | 136 151 rps, p50 1.6 ms |
| INSERT + COUNT(*) + SELECT, `/db-rw` (8 workers) | 2 738 rps, p50 82.9 ms | 581 rps, p50 438 ms | 2 872 rps, p50 77.6 ms |

Swoole is faster on the cheap paths, but its concurrency rests on hooks into the
existing PHP drivers: whatever the hooks do not cover blocks the whole worker (as
`ext-mongodb` does). In SConcur a feature is ordinary async Rust on top of a
mature Rust driver, which makes new features easier to add and to maintain.

Where SConcur does not win — single cheap queries, megabyte payloads, CPU-bound
handlers — is listed just as plainly in the table
["Is SConcur for you?"](docs/positioning.md#is-sconcur-for-you), next to the
[feature benchmarks](docs/benchmarks.md) and the
[behaviour under load](docs/load-testing.md).

## Idea

Regular PHP is synchronous: `sleep()`, a PDO query, an HTTP call — each one
blocks the process, and they run strictly one after another. Two one-second
operations take two seconds.

SConcur runs such operations at the same time. You swap the blocking calls for
SConcur equivalents (see [What it replaces](#what-it-replaces)), wrap them in
coroutines (closures that `WaitGroup` runs each in its own PHP Fiber), and the
work moves into the extension and runs there in parallel. The total time is
bound by the slowest operation, not by their sum. PHP stays a thin
orchestration layer; all concurrency lives below it.

## Example

Two coroutines run at the same time, each a one-second operation. Sequentially
this would be about two seconds; concurrently it is about one.

```php
use SConcur\WaitGroup;
use SConcur\Features\Sleeper\Sleeper;

$start = microtime(true);

$waitGroup = WaitGroup::create();

// coroutine 1: a one-second operation (instead of the blocking sleep())
$waitGroup->add(function () {
    Sleeper::sleep(seconds: 1);

    return 1;
});

// coroutine 2: the same operation again
$waitGroup->add(function () {
    Sleeper::sleep(seconds: 1);

    return 2;
});

$waitGroup->waitResults();

$seconds = round(microtime(true) - $start, 2);

echo "done in {$seconds} s" . PHP_EOL;
```

Output: `done in 1 s` — two one-second operations ran in parallel.

## What it replaces

Operations and clients — wrapped in a coroutine (`$waitGroup->add()` +
`$waitGroup->wait*()`), they run concurrently instead of blocking the process:

| Native PHP | SConcur | What changes |
| --- | --- | --- |
| `sleep()`, `usleep()` | `Sleeper::sleep()`, `Sleeper::usleep()` | pause for seconds or microseconds |
| `PDO` / `mysqli` (MySQL) | `Features\Mysql\Connection` | queries, transactions, SELECT streaming; a connection pool in the extension |
| `PDO` (PostgreSQL) | `Features\Pgsql\Connection` | the same SQL feature on the sqlx `postgres` driver |
| `mongodb/mongodb`, `ext-mongodb` | `Features\Mongodb\Connection\*` | CRUD, aggregation, cursors; BSON values are `SConcur\Features\Mongodb\Bson\*` |
| `curl`, `file_get_contents`, Guzzle | `Features\HttpClient\HttpClient` (PSR-18) | response streaming, download straight to a file inside the extension |
| `fsockopen`, `stream_socket_client` | `Features\SocketClient\SocketClient` | TCP with length-prefix framing |
| a WS client library | `Features\WsClient\WsClient` | text/binary messages |
| `ext-amqp`, `php-amqplib` (RabbitMQ) | `Features\Amqp\*` | a consumer suspends its coroutine, not the worker; settling belongs to the delivery |
| `ext-redis` (phpredis), predis | `Features\Redis\Connection` | commands of many coroutines share one socket as a pipeline; pub/sub and cursors stream |
| `file_get_contents`, `fwrite`, `copy`, `scandir`, `hash_file` | `Features\Files\Files` | file operations on the runtime instead of the PHP thread; copy, hashing and listing never move their bytes across |

Long-lived servers:

| Native PHP | SConcur | What changes |
| --- | --- | --- |
| PHP-FPM, RoadRunner, Swoole, Workerman | `Features\HttpServer\HttpServer` (PSR-7) | HTTP server |
| `stream_socket_server` | `Features\SocketServer\SocketServer` | TCP server |
| Ratchet, Workerman (WS) | `Features\WsServer\WsServer` | WebSocket server |

## How it works

`WaitGroup` wraps each closure in a `Fiber`. When an async feature is called, the
coroutine suspends and the task goes to the extension, onto its own runtime task.
Every `WaitGroup` owns one flow — the group of tasks that belong to it on the
extension side. A single process-wide `Scheduler` waits on the extension
(`waitAnyBatch`): it blocks until the first result of any flow is ready, picks up the
results that are already ready together with it in one crossing of the boundary, and
resumes the coroutine each result belongs to (the result carries its owner). Results
arrive in task-completion order, not in `add()` order.

The number of concurrently live coroutines in a group is unlimited by default.
To bound memory or a DB connection pool, set a limit:
`WaitGroup::create(maxConcurrency: N)` — excess `add()` calls queue and start as
slots free up.

Details — the "PHP Fiber ↔ runtime task" diagrams, the layers and the task
lifecycle — in [docs/architecture.md](docs/architecture.md).

## Why an extension, and why Rust

The whole concurrency model reduces to one primitive: a channel. Every task runs
as its own task on the runtime, and the results of every flow land in one shared
bounded channel. PHP runs no event loop and polls nothing: the `Scheduler` blocks
on that channel as described above. Which task finished first is decided by the
channel; PHP only resumes the matching coroutine.

Everything else follows from that:

- A feature is one async Rust function. You write the handler; the runtime runs
  it as a task and puts the result into the channel. No promises, no callbacks,
  no event-loop reasoning on the PHP side.
- Mature drivers are reused as-is — the MongoDB driver, sqlx, hyper, reqwest,
  lapin, fastwebsockets — and run concurrently right away. No waiting for async
  PHP drivers or extensions.
- The C glue does not grow per feature. It exports the task calls (`push`, `next`,
  `wait` and its `waitAny*` variants, `tasksCount`, `stopFlow`), the lifecycle
  (`ping`, `version`, `destroy`), the preemption switch
  (`armPreemption`/`disarmPreemption`: the timer that lets the scheduler pause a busy
  coroutine, see [coroutine switching](docs/coroutine-switching.md)) and process
  control (`process`: fork, reap, signals — what a worker master needs, synchronous
  and without the runtime, since a process that forks must not run threads). A new
  feature is data (a `MethodEnum` value, a payload DTO, a Rust handler), not a new C
  symbol, and so is a new process command. A long-lived server or consumer adds a
  control function or two, like `httpStopAccepting`, which stops accepting new
  connections while the ones in progress are finished.
- One transport and one streaming model for everything: payload DTOs plus the
  streaming states behind `next()` — MongoDB cursors, HTTP client bodies, socket
  frames, WS messages all travel the same mechanism, and the sender waits when
  the reader falls behind.
- One API for sync and async: no separate "async" and "sync" variants of the
  same function. The same call works inside a `WaitGroup` (concurrent) and
  outside it (an ordinary blocking call); concurrency is chosen by the caller,
  not by the feature author.
- A feature gets the runtime for free: nested coroutines, cancellation of its
  tasks when their group stops, coroutine deadlines, graceful shutdown with
  unwinding.
- Client and server features expose PSR interfaces (PSR-7/17, PSR-18) with
  injected factories, so they drop into any application without adapters.

## Use and limitations

- A long-lived process is where the gain is real, and that is what the library
  is tested on: workers, daemons, console commands, and the HTTP, WebSocket and
  socket servers themselves, which are ordinary PHP scripts listening on a port
  (the Swoole / ReactPHP model). It also drops into a long-lived process you
  already run, including a RoadRunner worker. Nothing checks the SAPI.
- PHP-FPM is supported. Either style works inside a request: a plain
  synchronous call, or several operations at once through a `WaitGroup`. A pool
  of 4 static workers, each request running twelve 100 ms coroutines at the
  same time, answers in ~102 ms rather than 1200 (`ext/check/fpm-check.sh`) — a
  worker rebuilds the runtime after the master forks it. Connections are pooled
  inside the extension (one pool per DSN, per MongoDB URI, per set of AMQP
  credentials), shared by every coroutine of the process, so a request opens no
  connection of its own while the pool is alive. What FPM does not give is
  concurrency *between* requests: the request ends when its work does, and the
  pools go with it, because releasing the extension at request shutdown closes
  them.
- `pcntl_fork` is best called **before** the first asynchronous SConcur call
  (the same rule `WorkerMaster` enforces). If a process does fork after the
  extension has already started work, only the forking thread survives into the
  child and the extension notices and rebuilds its Tokio runtime on the child's
  next call, leaving the parent unaffected — however, POSIX-level `fork()` in a
  multithreaded process is inherently fragile if another thread holds a libc
  lock, so prefer forking before any async call.
- NTS (non-thread-safe) only. A ZTS PHP refuses to load the NTS `.so` outright,
  and rebuilding it for ZTS would not help: the extension holds its state per
  process on the assumption that one PHP thread issues every call, while the PHP
  side numbers flows with a class static that a ZTS build gives each thread a
  copy of — two request threads would collide on the same flow key.
- Linux only — core-count detection, `/proc`, `SO_REUSEPORT`, the master's
  `flock`.
- Prebuilt `sconcur.so` release binaries target Linux `x86_64` with **glibc ≥ 2.34**
  (Debian 12+, Ubuntu 22.04+, RHEL 9+, official Debian-based `php:8.4-cli` /
  `php:8.4-fpm` images). Older glibc distributions (Debian 11, Ubuntu 20.04,
  RHEL 8) and Alpine Linux (`musl`) cannot load the prebuilt `.so` and must
  compile the extension locally via `ext/build.sh`.
- `exit()`/`die()` with active tasks is safe but loses their results. The
  shutdown handler unwinds unfinished coroutines (finally blocks run,
  transactions roll back, cursors and flows are released), then the process exits
  normally. Better to run tasks to completion or stop them explicitly
  (`WaitGroup::stop()`).
- A `WaitGroup` left without a wait — the code that filled it throws or returns
  first — is not stopped when its variable goes: its running members hold it and
  run to their own end, and one that never ends lives as long as the process. Wait
  for the group or call `stop()` in a `finally`.
- Concurrent mode is optional. Any feature can be called outside a `WaitGroup` as
  an ordinary synchronous call: outside a Fiber `FeatureExecutor` detects the
  non-async context and simply waits for the result (`Extension::wait`).

```php
// synchronous, without WaitGroup — returns the result immediately
$collection->insertOne(['name' => 'example']);
```

## Tested versions

The environment the project is built and tested against in CI:

| Component | Version |
| --- | --- |
| PHP | 8.4.15 (NTS) |
| Rust (extension build) | 1.98.0 |
| MongoDB (server) | 8.0.5 |
| ext-mongodb (PHP extension, tests and benchmarks only) | 1.21.16 |
| mongodb/mongodb (composer package, tests and benchmarks only) | 1.21.3 |
| MySQL (server) | 8.4 |
| PostgreSQL (server) | 16 |
| RabbitMQ (server) | 4.1 |
| ext-amqp (PHP extension, tests and benchmarks only) | 2.2.0 |
| Redis (server) | 8.2 |
| ext-redis / phpredis (PHP extension, tests and benchmarks only) | 6.3.0 |

The crates the core is built on:

| Crate | Version | Used for |
| --- | --- | --- |
| tokio | 1.53 | the async runtime every task runs on |
| sqlx | 0.9 | MySQL and PostgreSQL |
| mongodb | 3.9 | MongoDB |
| lapin | 4.10 | AMQP |
| redis | 1.7 | Redis |
| hyper | 1.11 | the HTTP server |
| reqwest | 0.13 | the HTTP client |
| fastwebsockets | 0.10 | the WebSocket server and client |

## Documentation

- [Console commands](docs/cli.md) — `sconcur-load`, `sconcur-status`.
- [Architecture](docs/architecture.md) — Fiber ↔ runtime task, the scheduler, the
  layers, the task lifecycle.
- [Coroutine switching](docs/coroutine-switching.md) — `Scheduler::switch()` and
  the opt-in automatic preemption of the long-lived workers, for CPU-bound code.
- [Coroutine timeout](docs/coroutine-timeout.md) — `Deadline::run()` and
  `add(timeoutMs: …)`: work that is unwound when it runs too long.
- [Coroutine context](docs/coroutine-context.md) — per-coroutine key-value store.
- [MongoDB](docs/mongodb.md) — collection operations, cursors, BSON types.
- [MySQL](docs/mysql.md) — the universal SQL feature: bindings, streaming,
  transactions, the pool.
- [PostgreSQL](docs/pgsql.md) — the same feature's second driver; PG specifics.
- [HTTP server](docs/http-server.md) — PSR-7 daemon, a request per coroutine.
- [Socket server (TCP)](docs/socket-server.md) — length-prefix framing, push
  model.
- [WebSocket server](docs/websocket-server.md) — HTTP-Upgrade listener + push
  model.
- [HTTP client](docs/http-client.md) — async PSR-18 client with response
  streaming.
- [Socket client (TCP)](docs/socket-client.md) — the socket server's dial-side
  mirror.
- [WebSocket client](docs/websocket-client.md) — the WS server's dial-side
  mirror.
- [AMQP (RabbitMQ)](docs/amqp.md) — publishing, topology and consumers that
  suspend a coroutine instead of the worker.
- [Redis](docs/redis.md) — commands, pipelines and transactions, blocking
  commands, cursors, pub/sub.
- [Files](docs/files.md) — file operations off the PHP thread: reads and writes,
  metadata, directories, streams and a chunked writer.
- [Worker master](docs/worker-master.md) — a supervisor for pools of workers, built in
  the process that loaded the application; every worker is a fork of it.
- [Server statistics](docs/admin-stats.md) — `GET /api/stats`, live panel, SSE,
  Prometheus.
- [How to add a new feature](docs/adding-a-feature.md) — step by step, with and
  without streaming.
- [How to add a new server](docs/adding-a-server.md) — the Serve/Respond pattern
  and the serve loop.
- [Values across the boundary](docs/value-conversion.md) — how a PHP value reaches
  the core and comes back, objects included, and how to add a value class.
- [Feature benchmarks](docs/benchmarks.md) — per-feature measurements
  (native/sync/async).
- [Load testing](docs/load-testing.md) — server behaviour under load with all I/O
  features at once.
- [Benchmark catalog](docs/bench-catalog.md) — every benchmark, soak and profiler as a
  file tree: how to run each and what it is for.
- [Positioning](docs/positioning.md) — SConcur vs php-fpm, RoadRunner and Swoole.
- [The move to Rust](docs/rust-core.md) — why the core was ported from Go, the
  bar it had to clear and what was measured.

## Build

The extension core is `ext/` (Rust). It builds into `ext/build/sconcur.so`:

```shell
make ext-build
```

## echo test

```shell
php -d extension=./ext/build/sconcur.so -r "echo \SConcur\Extension\ping('hello') . PHP_EOL;"
```

## Roadmap

In the order it is meant to happen:

- Installation through [PIE](https://php.github.io/pie/) — `pie install` for the
  extension, instead of taking `sconcur.so` from the releases and writing the
  `extension=` line by hand.
- Stopping a single coroutine from anywhere, not just the whole flow. The other
  half of this — a deadline on one — is done, see
  [coroutine timeout](docs/coroutine-timeout.md).
- The `Std` feature — SConcur equivalents of the remaining standard PHP
  functions that block the worker: password hashing, plus sleep, which absorbs
  `Sleeper`. File I/O is done and shipped as [Files](docs/files.md). json, gzip
  and hash are candidates, not a promise: each has to pass a benchmark first.
  Their native implementations are C already, and what the extension buys there
  is a free PHP thread, not speed.

Deferred on purpose: splitting the core and the features into separate packages,
and optimizing the synchronous path (a call outside a coroutine opens a task group
of its own and costs three calls into the extension: `push`, `wait`, `stopFlow`).
Both are worth doing; neither moves a single verdict in
[positioning](docs/positioning.md#is-sconcur-for-you).
