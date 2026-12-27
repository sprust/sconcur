English | [Русский](socket-client.ru.md)

# Socket client (TCP)

An asynchronous TCP client with length-prefix framing — the dial-side mirror of
the [socket server](socket-server.md), just as the [HTTP client](http-client.md)
is the pair to the HTTP server. All network I/O (DNS, dial, read, write) lives
in the extension: `connect()` goes into a runtime task, the coroutine (a PHP fiber
the scheduler suspends while the extension works) suspends, so dozens of
connections can be dialled at the same time. Outside a `WaitGroup` the same API
works synchronously.

The model is a long-lived bidirectional connection, not request-response: the
application dials, gets a `Connection` and drives the dialogue itself. The framing
codec is shared with the socket server (`ext/src/socket/`), so a SConcur client
and a SConcur server are compatible out of the box.

## Quick start

```php
use SConcur\Features\SocketClient\SocketClient;

$client = new SocketClient();

$connection = $client->connect('127.0.0.1:9100');

$connection->write('ping');
$reply = $connection->read();          // ?string

$connection->close();
```

A connection belongs to the flow it was opened in — the group of tasks a
`WaitGroup` owns inside the extension (a server handler has one of its own). When
that flow ends (`waitResults()` returns, the group is stopped, the handler
returns), a connection still open is closed, so finish the dialogue inside the
group that called `connect()`. Outside a coroutine (synchronous calls),
`AbstractConnection::__destruct()` releases the connection's flow automatically if
`close()` was not called.

## Connection: read / write / close

`Connection` (`src/Features/SocketClient/Dto/Connection.php`, shared base class —
`src/Features/Socket/Dto/AbstractConnection.php`):

| Member | Description |
| --- | --- |
| `read(): ?string` | the next inbound frame; `null` — the peer closed its side (EOF), the connection ended, or the input limit was exceeded. Cooperatively suspends the coroutine |
| `write(string $data): void` | send a frame to the peer; waits until it has actually been flushed, so a fast writer cannot outrun the peer. Throws `SocketClientConnectionClosedException` if the connection is broken |
| `close(): void` | close the connection (idempotent; does nothing if the connection is already gone) |
| `isClosed(): bool` | whether the connection is closed |
| `id`, `remoteAddr`, `localAddr` | identifier and addresses |

Between reads and writes you can make asynchronous calls (Sleeper, Mongodb, SQL,
HTTP client) — the coroutine suspends cooperatively, other connections keep
running.

## Running connections concurrently

```php
use SConcur\WaitGroup;

$client    = new SocketClient();
$waitGroup = WaitGroup::create();

foreach ($addresses as $address) {
    $waitGroup->add(function () use ($client, $address) {
        $connection = $client->connect($address);

        $connection->write('hello');
        $reply = $connection->read();

        $connection->close();

        return $reply;
    });
}

/** @var array<int|string, ?string> $replies */
$replies = $waitGroup->waitResults(); // total time ≈ the slowest connection
```

## Options and timeouts

`SConcur\Features\SocketClient\SocketClientOptions` (`readonly`), all timeouts in
ms; the PHP defaults mirror the extension's.

| Option | Default | Purpose |
| --- | --- | --- |
| `connectTimeoutMs` | `10000` | limit on establishing the TCP connection (dial; `0` falls back to `10000` ms) |
| `readTimeoutMs` | `0` (off) | idle timeout waiting for an inbound frame in `read()` |
| `writeTimeoutMs` | `30000` | max time to write one frame (`0` falls back to `30000` ms; outbound frames are capped at `uint32` max, `4 GiB - 1`) |
| `maxMessageBytes` | `1048576` (1 MiB) | length limit of one inbound frame (`0` falls back to `1048576` bytes); frames above 64 KiB are read incrementally and exceeding the limit ends the input (`read()` → `null`) |

```php
$client = new SocketClient(new SocketClientOptions(
    connectTimeoutMs: 5_000,
    readTimeoutMs:    30_000,
    writeTimeoutMs:   10_000,
    maxMessageBytes:  4 * 1024 * 1024,
));
```

## Error handling

| Case | Exception |
| --- | --- |
| Failed to dial (connection refused, DNS failure, connect timeout) | `SConcur\Exceptions\SocketClient\SocketClientConnectException`, thrown by `connect()` |
| `write()` to a broken connection | `SConcur\Exceptions\SocketClient\SocketClientConnectionClosedException` |
| The peer closed the connection / EOF / idle timeout / `maxMessageBytes` exceeded | not an exception — `read()` returns `null` |

A dial failure's message keeps the extension's `net:` marker.
`FlowStoppedException` propagates directly from `connect()`, `read()`, `write()`,
and `close()` without being wrapped.

## Internals

PHP (`src/Features/SocketClient/`): `SocketClient::connect()` assembles a
`ConnectPayload`, dials via `FeatureExecutor::exec()`, decodes `ConnectionMeta`
(`cid`/`ra`/`la`) and builds a `Dto\Connection` whose inbound stream key is the
connect result key. `Dto\Connection` is a thin subclass of
`Features\Socket\Dto\AbstractConnection` (shared with the socket server) plugging
in `SendPayload`/`ClosePayload` and the matching exception;
`SocketClientCommandEnum` and `Payloads/` are the `Connect`/`Send`/`Close`
envelope, a mirror of the extension's structs.

Rust (`ext/src/features/socketclient/`): the connect path dials within
`connect_timeout_ms` and registers the streaming `ConnectionState` — the first
`next()` is the metadata, then the inbound frames — plus the write loop, cleaned
up on flow stop; `mod.rs` dispatches the commands, routing `Send`/`Close` by `cid`
into that write loop. The frame codec, `MessageState` and `dispatch` — the
hand-over that waits until the write loop reports the frame written — live in the
neutral `ext/src/socket/`, shared with the socket server.

## Not supported

TLS (later, as an option), unix sockets (TCP only), a connection pool / keep-alive
(every `connect()` is a new connection) and auto-reconnect (application side). The
library's general limits — see the [README](../README.md).

## Testing

PHP feature tests are in `tests/feature/Features/SocketClient/` — edge and error
cases plus the concurrency contract on `BaseAsyncTestCase`, run against a real
SConcur `SocketServer` brought up via `TestSocketServer`. The core's own unit
tests cover the shared `ext/src/socket/` module. The benchmark
(`make bench-socket-client c=20`) runs N round-trips to the demo server's
`msleep` endpoint, concurrent async against sequential native (raw PHP sockets)
and sync.

Run: `make test c="--filter=SocketClient"`, `make ext-test`.
