English | [Русский](admin-stats.ru.md)

# Server statistics

Aggregated statistics across the worker pools of the [master](worker-master.md): HTTP,
socket and WebSocket servers and queue consumers. Every worker pushes its snapshot
over a unix socket to the master once a second; the master keeps the pool state in
memory and serves it on its own port — `GET /api/stats`, a live HTML panel and an SSE
stream. Sampling and push happen inside the extension of the worker; the collector and
panel are pure PHP in the master, which never starts the extension's runtime.

## Contents

- [How it works](#how-it-works)
- [Quick start](#quick-start)
- [Endpoint and panel](#endpoint-and-panel)
- [Configuration](#configuration)
- [Metrics](#metrics)
- [Response format](#response-format)
- [Push-protocol contract](#push-protocol-contract)
- [Limits](#limits)

## How it works

Each worker is a separate process with its own counters, and a connection to the
shared port (a [`SO_REUSEPORT`](http-server.md#scaling-across-cores-so_reuseport)
socket per worker) lands in one of them — so
statistics cannot be collected by polling a single socket. Instead each worker
connects to the collector's unix socket (brought up by the master in
`runtimeDir` with `umask(0177)` and mode `0600`) on its first push, one interval
after it starts (and again after a failed write), and sends its snapshot there once
a second as a length-prefix frame (max `64 KiB`). The master is the sole consumer:
it caps concurrent collector connections at `256`, holds the last snapshot of each
worker in memory (keyed by connection), and serves the pool sum on a separate port.

A worker holds exactly one connection whatever mix it runs. A process that serves
WebSocket connections and consumes a queue at the same time reports both sections in
one snapshot rather than dialing twice — the collector reads a connection as a
worker, so a second connection would show the same pid as two workers with two
different start times.

Push is best-effort — with no collector (the master's panel or socket failed to bind,
or `SCONCUR_TELEMETRY_SOCKET` names a socket nobody listens on) the worker drops the
frame and keeps serving traffic. Closing the connection means the worker
is gone, so the master removes it from the live pool immediately: no files, no
liveness probes. A separate port keeps admin traffic away from application traffic
and gives a statistics endpoint to a socket server that has no HTTP routes; the
master's supervision loop multiplexes the telemetry sockets through
`stream_select` with a timeout equal to its own tick, so under a flood or a stuck
client it degrades the panel, not supervision.

```mermaid
flowchart TB
    master["Master (PHP) — collector (unix socket) and panel (/api/stats, /, /events)"]
    worker1["Worker #1 (extension pusher)"]
    worker2["Worker #2 (extension pusher)"]
    client["Browser / Prometheus / curl (Bearer)"]

    master <-->|"start and supervise / push snapshot every 1s (unix socket)"| worker1
    master <-->|"start and supervise / push snapshot"| worker2
    master <-->|"metrics / JSON / HTML / SSE"| client
```

## Quick start

Statistics turn on when both master settings are set: `panelPort` and `adminToken`.
The master brings up the collector and panel itself and injects the socket path
into the workers — nothing to configure on the worker side.

```php
$master = new WorkerMaster(
    runtimeDir: '/run/sconcur',
    groups: [
        new WorkerGroupConfig(name: 'http', role: $httpRole, workerCount: 8),
    ],
    name: 'sconcur-servers',
    panelPort: 8081,
    adminToken: '23c30b40...9894c3ec',
);
```

```sh
curl -H "Authorization: Bearer 23c30b40...9894c3ec" \
  http://localhost:8081/api/stats
```

The role stays as it is — `HttpServer` (or `SocketServer`/`WsServer`, or the AMQP
consumer) picks up the env the master sets on its own. The
socket and WebSocket pools serve the same endpoint, only with a `connections`
section instead of `requests`.

## Endpoint and panel

Everything is on the master's `panelPort`.

- `GET /api/stats` — the pool aggregate. The format follows `Accept`:
  `application/json` → JSON, `text/html` → HTML, anything else (no header, `*/*`,
  `text/plain`) → Prometheus metrics.
- `GET /` — the live HTML panel (meta-refresh every 2 s without embedding the token
  in the page body; responses carry `Cache-Control: no-store`,
  `Referrer-Policy: no-referrer`, `X-Content-Type-Options: nosniff`, and
  `X-Frame-Options: DENY`).
- `GET /events` — an SSE stream: one JSON aggregate a second (with
  `Cache-Control: no-cache`, `Referrer-Policy: no-referrer`, and
  `X-Content-Type-Options: nosniff`).
- Authorization — `Authorization: Bearer <token>`, compared in constant time; for
  the browser `?token=<token>` is also accepted.
- Resource limits: at most `64` concurrent panel clients, `16 KiB` max HTTP request
  size, and a `1 MiB` per-client write buffer (slow clients exceeding it are
  dropped). Non-SSE clients that do not send a complete request within 5 seconds are
  disconnected so unauthenticated slow connections cannot exhaust the client cap.
- A wrong or missing token gives `404` (not `401`, to avoid revealing the
  endpoint), as does any other path; a non-`GET` method with a valid token gives
  `405`.
- A bind error on the panel port or the unix socket is logged and does not take the
  master down — telemetry simply turns off.

## Configuration

Under the master two parameters are enough; the rest is derived from `runtimeDir`/`name`.

| `WorkerMaster` parameter | Purpose | Default |
|---|---|---|
| `panelPort` | panel/endpoint port; needed together with the token | `0` (off) |
| `adminToken` | endpoint token; needed together with the port | empty (off) |
| `panelHost` | bind address for the panel HTTP listener (`0.0.0.0` to expose externally) | `127.0.0.1` |

The worker reads its part from env (the master sets it; set it by hand only when
running without a master):

| Worker variable | Purpose | Default |
|---|---|---|
| `SCONCUR_TELEMETRY_SOCKET` | collector unix socket; empty = push off | empty |
| `SCONCUR_SERVER_NAME` | snapshot label; the master sets `<group>:<slot>` | `sconcur-server` |
| `SCONCUR_TELEMETRY_INTERVAL_MS` | snapshot push cadence; memory and CPU are read every 5 s, or on every push when it is slower | `1000` |

Under the master the socket is `<runtimeDir>/<name>.telemetry.sock`, set only when
telemetry is enabled. A server's own constructor parameters (`telemetrySocket`,
`serverName`, `telemetryIntervalMs`) win over the environment unless they are left `null`; an empty `telemetrySocket` turns the push off for that server even under a master. A queue consumer has no such parameters — the
extension reads the socket and the pool name from the environment, and labels its
snapshots `<group>:<slot>` from what the master set. Several masters on one machine
need different `panelPort`s and a different `runtimeDir` or `name`.

## Metrics

Worker numbers come from the extension (`/proc`, `runtime`, its own counters); the
`master` section is sampled by the PHP master from its own `/proc`. Process metrics
are shared by every kind of worker; the workload section says which kind reported:
HTTP has `requests`, socket and WebSocket have `connections`, a queue consumer has
`consumers`. A section nobody reported is absent rather than zeroed, so a master
running unlike pools shows each of them beside the others.

| Field | What it is | Source |
|---|---|---|
| `memory.rssBytes` | RSS of the whole process (with the extension) | `/proc/self/status` `VmRSS` |
| `memory.pssBytes` | PSS: the process's share of its resident memory, a page shared with other processes divided among them | `/proc/self/smaps_rollup` `Pss` |
| `memory.swapPssBytes` | the same share of what the process has in swap | `/proc/self/smaps_rollup` `SwapPss` |
| `cpuPercent` | CPU usage by the process between the last two readings | diff of `/proc/self/stat` |
| `runtimeTasks` | live tasks in the extension's runtime | the runtime's own metrics |
| `startedAt` / `uptimeSeconds` | when the worker's serve loop started (UTC) and its lifetime | serve-loop start |
| `requests.completed` | requests served (HTTP) | counter |
| `requests.avgMs` | average request duration | sum / count |
| `requests.inFlight` | in progress right now | registry of the requests being handled |
| `requests.inFlight1to5s` / `inFlight5to15s` / `inFlightOver15s` | of those, by age [1s,5s) / [5s,15s) / ≥15s | age of the requests being handled |
| `connections.active` / `totalAccepted` | connections open now / accepted over all time | counter |
| `consumers.coroutines` | consumers open — one per coroutine (a handler running in a PHP Fiber of its own), so the capacity in use | consumer registry |
| `consumers.delivered` | deliveries handed to PHP (queue consumer) | counter |
| `consumers.acked` / `refused` | deliveries acknowledged / nacked or rejected, counted as deliveries rather than as commands | the `ack`, `nack` and `reject` commands themselves |
| `consumers.timed` | of those, how many had a handler time to measure (an auto-acknowledged delivery has none) | registry of the deliveries being handled |
| `consumers.avgMs` | average time a delivery spends in a handler | delivery → its acknowledgement |
| `consumers.inFlight` | delivered and not settled yet | registry of the deliveries being handled |
| `consumers.inFlight1to5s` / `inFlight5to15s` / `inFlightOver15s` | of those, by age [1s,5s) / [5s,15s) / ≥15s | age of the deliveries being handled |
| `master.pid` / `startedAt` / `uptimeSeconds` | the master process itself | master |
| `master.memory.*` / `master.cpuPercent` | memory and CPU of the master | `/proc/self/*` |

All date-time fields are UTC (ISO-8601 with a `+00:00` offset). The duration
buckets are exclusive: a request that has been running for 7 s lands only in
`inFlight5to15s`. In `totals`, `requests.avgMs` is weighted by workers'
`completed` and `consumers.avgMs` by `consumers.timed`, while `cpuPercent` is the
sum of per-process values and can exceed 100%.

RSS counts a page shared between processes whole in each of them: what a worker
inherited from the master, the PHP binary, the libraries. Summed over a pool, it
overstates the memory the pool takes. PSS divides such a page among the processes
that map it, so the PSS of the workers plus that of the master is what the pool
takes; add `swapPssBytes` to count what has gone to swap. PSS does not show a leak:
under memory pressure the kernel drops clean file pages and PSS falls while nothing
was freed, and a worker's PSS moves when a neighbour starts or exits. For a leak, see
[load-testing](load-testing.md).

Memory and CPU are read every 5 s, and the snapshots in between repeat them. The
kernel answers PSS by walking the process's page tables (0.2 ms for a 60 MB worker,
a few milliseconds for a 500 MB one) and holds its memory-map lock for that time: a
PHP thread that maps or unmaps memory at that moment waits. The extension reads it
on its thread pool for blocking calls, so its own runtime does not wait.

The consumer numbers cost nothing extra on the wire: a delivery is counted where it
leaves for PHP, and settled by the `basic.ack`, `basic.nack` or `basic.reject` that
PHP was going to send anyway. They are the worker process's own — a worker that
finishes and is replaced starts its counters afresh, exactly as a server's `completed`
does.

`snapshotAgeMs` is computed by the master's own clock from the moment the frame
was received, so it does not depend on clock skew; a live connection with no fresh
snapshot for longer than 15 s flags the worker `hung`, and after 60 s of silence
the collector closes and evicts the connection. That catches a wedged worker
runtime (the pusher task itself stalled), not a stuck request handler — the
pusher is independent and keeps sending snapshots as long as the extension's runtime is
alive.

A stuck handler is the other counter's business. `watchdogKills` is how many workers
of a pool the master's [watchdog](worker-master.md#stuck-worker) has killed since it
started, and it rises exactly where `workersHung` does not: a worker whose PHP thread
froze keeps its runtime pushing snapshots, so it never looks `hung`. It is counted by
the master, not reported by a worker — the evidence a worker was killed is the
heartbeat it stopped sending. Alert on it rising, not on its value, which only says
how long this master has been up.

## Response format

The same data in three representations, chosen by `Accept`. The HTTP pool's JSON:

```json
{
  "generatedAt": "2026-06-24T12:00:00+00:00",
  "name": "sconcur-servers",
  "workersTotal": 8,
  "workersHung": 0,
  "watchdogKills": 0,
  "master": {
    "pid": 12340,
    "startedAt": "2026-06-24T11:00:00+00:00",
    "uptimeSeconds": 3600.0,
    "memory": { "rssBytes": 16777216, "pssBytes": 8388608, "swapPssBytes": 0 },
    "cpuPercent": 0.6
  },
  "totals": {
    "memory": { "rssBytes": 335544320, "pssBytes": 209715200, "swapPssBytes": 0 },
    "cpuPercent": 28.4,
    "runtimeTasks": 192,
    "requests": { "completed": 843210, "avgMs": 2.6, "inFlight": 41, "inFlight1to5s": 12, "inFlight5to15s": 4, "inFlightOver15s": 1 }
  },
  "groups": [
    {
      "name": "http",
      "workersTotal": 8,
      "workersHung": 0,
      "watchdogKills": 0,
      "totals": {
        "memory": { "rssBytes": 335544320, "pssBytes": 209715200, "swapPssBytes": 0 },
        "cpuPercent": 28.4,
        "runtimeTasks": 192,
        "requests": { "completed": 843210, "avgMs": 2.6, "inFlight": 41, "inFlight1to5s": 12, "inFlight5to15s": 4, "inFlightOver15s": 1 }
      }
    }
  ],
  "workers": [
    {
      "pid": 12346,
      "group": "http",
      "hung": false,
      "snapshotAgeMs": 600,
      "startedAt": "2026-06-24T11:54:47+00:00",
      "uptimeSeconds": 312.5,
      "memory": { "rssBytes": 41943040, "pssBytes": 26214400, "swapPssBytes": 0 },
      "cpuPercent": 3.7,
      "runtimeTasks": 24,
      "requests": { "completed": 105432, "avgMs": 2.4, "inFlight": 7, "inFlight1to5s": 2, "inFlight5to15s": 1, "inFlightOver15s": 0 }
    }
  ]
}
```

In a socket or WebSocket pool `connections` takes the place of `requests`, both in
`totals` and on each worker:

```json
"connections": { "active": 12, "totalAccepted": 34567 }
```

The Prometheus format (the default) carries the summed `sconcur_pool_*`, the master
metrics `sconcur_master_*`, the per-pool `sconcur_group_*` and the per-worker
`sconcur_worker_*` (with a `pid` label). Start date-times are served as unix seconds
(`*_start_time_seconds`) — Prometheus carries no strings:

```text
# HELP sconcur_pool_requests_completed_total Requests completed across the pool.
# TYPE sconcur_pool_requests_completed_total counter
sconcur_pool_requests_completed_total{name="sconcur-servers"} 843210
sconcur_pool_deliveries_total{name="sconcur-servers"} 51204
sconcur_master_start_time_seconds{name="sconcur-servers"} 1782298800
sconcur_master_memory_rss_bytes{name="sconcur-servers"} 16777216
sconcur_master_memory_pss_bytes{name="sconcur-servers"} 8388608
sconcur_group_workers{name="sconcur-servers",group="http"} 8
sconcur_group_memory_rss_bytes{name="sconcur-servers",group="http"} 335544320
sconcur_group_memory_pss_bytes{name="sconcur-servers",group="http"} 209715200
sconcur_worker_start_time_seconds{name="sconcur-servers",pid="12346",group="http"} 1782302087
sconcur_worker_requests_completed_total{name="sconcur-servers",pid="12346"} 105432
```

Four scopes, told apart by their prefix and their labels:

| Family | Scope | Labels |
| --- | --- | --- |
| `sconcur_pool_*` | every worker of the master together: worker and hung counts, watchdog kills, CPU, RSS, PSS, runtime tasks, and the workload — `requests`, `connections`, `deliveries` (the queue workload) | `name` |
| `sconcur_group_*` | one pool: its worker count, hung count, watchdog kills, CPU, RSS, PSS and runtime tasks | `name`, `group` |
| `sconcur_master_*` | the master process itself | `name` |
| `sconcur_worker_*` | one worker | `name`, `pid`; `group` on the process metrics only |

Workload is summed only under `sconcur_pool_*`, across every worker of the master:
`sconcur_group_*` carries the process metrics, because adding up requests and
deliveries per group would need a family per kind of pool. The per-worker workload
series (`sconcur_worker_requests_*`, `sconcur_worker_connections_*`) carry no `group`
label, and there are none for deliveries, so Prometheus cannot show one pool's
workload on its own.

In the JSON view `groups` sums each pool of the master on its own, workload included,
while `totals` sums all of its workers. Adding up the workload of unlike pools means
nothing, so the workload numbers are read off `groups`; in `totals` it is memory, CPU
and runtime tasks that carry meaning. A worker says which pool it belongs to in `group`,
taken from the `<group>:<slot>` label it stamps its snapshots with.

## Push-protocol contract

The worker→collector channel is an open contract, so the collector can be a
third-party supervisor too:

- transport: unix socket (`SOCK_STREAM`), path — `SCONCUR_TELEMETRY_SOCKET`;
- framing: 4-byte big-endian length prefix + body (the same codec as the
  [socket server](socket-server.md));
- body: UTF-8 JSON, envelope `{"t":"snapshot","s":<snapshot>}`; the snapshot carries
  `name` (the label), `pid`, `startedAtMs` and `updatedAtMs` (epoch ms) and the
  worker fields of the [metrics](#metrics) table — the collector renders `startedAt`
  from `startedAtMs` and ages the snapshot by its own clock;
- semantics: best-effort, at-most-once (a lost frame is not resent), no ack; the
  collector holds last-value per connection, and closing the connection means the
  worker is gone;
- one connection per worker process: a snapshot carries every section that process
  has, and the same pid never arrives on two connections.

## Limits

- Observability is master-only: without the master there are no statistics. The
  workers are forks of the master and leave with it, so a master restart is a
  blackout for the whole stop and start — the application loading included — plus
  up to one interval (≤1 s) until the new workers push, and the counters start from
  zero.
- `requests.avgMs` is the average over the worker's whole lifetime, so it smooths
  spikes (percentiles are a possible future improvement).
- A snapshot goes out once an interval (1 s by default); the memory and CPU in it are
  read every 5 s. No source stops the process to read it, though reading PSS holds
  the memory-map lock for the walk (see above).

---

See also: [HTTP server](http-server.md), [Socket server](socket-server.md),
[Worker master](worker-master.md).
