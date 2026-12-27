<?php

declare(strict_types=1);

namespace SConcur\Telemetry;

use Closure;
use SConcur\Telemetry\Dto\Aggregate;
use SConcur\Telemetry\Render\HtmlRenderer;
use SConcur\Telemetry\Render\JsonRenderer;
use SConcur\Telemetry\Render\PrometheusRenderer;
use SensitiveParameter;

/**
 * The telemetry panel's serve side: a non-blocking HTTP/1.1 + SSE server that
 * answers GET /api/stats (content-negotiated JSON / Prometheus / HTML), GET / (the
 * live HTML panel, meta-refreshing) and GET /events (an SSE stream of the aggregate
 * JSON). Auth is a Bearer token (also accepted as ?token= so a browser can open the
 * panel); a bad or missing token is 404 to hide the endpoint, a non-GET is 405.
 *
 * Every socket is non-blocking and output is buffered per client and flushed on
 * writability — the master's supervision loop is never blocked on a slow client. SSE
 * is lossy: a client whose buffer would grow unbounded is dropped.
 */
class PanelServer
{
    protected const int READ_CHUNK_BYTES = 8_192;

    protected const int MAX_REQUEST_BYTES = 16_384;

    protected const int MAX_CLIENTS = 64;

    protected const int MAX_CLIENT_BUFFER_BYTES = 1_048_576;

    protected const int DEFAULT_CLIENT_READ_TIMEOUT_SECONDS = 5;

    /** @var null|resource the TCP listener, or null until start() */
    protected $listener = null;

    /** The port the listener actually bound; 0 until start() succeeds. */
    protected int $boundPort = 0;

    /** @var array<int, resource> client id => stream */
    protected array $clients = [];

    /** @var array<int, int> client id => monotonic hrtime(true) when accepted */
    protected array $acceptedAtNs = [];

    /** @var array<int, string> client id => unparsed request buffer */
    protected array $inputs = [];

    /** @var array<int, string> client id => pending output buffer */
    protected array $outputs = [];

    /** @var array<int, bool> client id => true once it is an open SSE stream */
    protected array $sse = [];

    /** @var array<int, bool> client id => true once its single request has been handled */
    protected array $handled = [];

    /** @var array<int, bool> client id => true once the response is fully queued (close after flush) */
    protected array $closing = [];

    protected JsonRenderer $jsonRenderer;

    protected PrometheusRenderer $prometheusRenderer;

    protected HtmlRenderer $htmlRenderer;

    /**
     * @param null|Closure(string): void $logError
     */
    public function __construct(
        protected readonly int $port,
        #[SensitiveParameter]
        protected readonly string $token,
        protected readonly string $name,
        protected readonly Store $store,
        protected readonly Aggregator $aggregator,
        protected readonly MasterMetrics $masterMetrics,
        protected readonly WatchdogCounters $watchdogCounters,
        protected readonly ?Closure $logError = null,
        protected readonly string $host = '127.0.0.1',
        protected readonly float $clientReadTimeoutSeconds = self::DEFAULT_CLIENT_READ_TIMEOUT_SECONDS,
    ) {
        $this->jsonRenderer       = new JsonRenderer();
        $this->prometheusRenderer = new PrometheusRenderer();
        $this->htmlRenderer       = new HtmlRenderer();
    }

    /**
     * Binds the TCP panel listener in non-blocking mode. Returns false on failure —
     * telemetry is optional and must never take the master down.
     */
    public function start(): bool
    {
        $bindHost = str_contains($this->host, ':') && !str_starts_with($this->host, '[')
            ? '[' . $this->host . ']'
            : $this->host;
        $listener = @stream_socket_server('tcp://' . $bindHost . ':' . $this->port, $errno, $errstr);

        if ($listener === false) {
            $this->log(sprintf('telemetry panel bind %s:%d failed: %s', $this->host, $this->port, $errstr));

            return false;
        }

        stream_set_blocking($listener, false);

        $name = (string) stream_socket_get_name($listener, false);

        $this->listener  = $listener;
        $this->boundPort = (int) substr($name, (int) strrpos($name, ':') + 1);

        return true;
    }

    /**
     * The port the panel is actually listening on, 0 before a successful start(). It
     * differs from the requested one when port 0 was asked for: the kernel then picks a
     * free port, and reading it back here is the only way to learn which — asking for a
     * specific port instead means guessing one that is free and racing everything else
     * on the host for it. (The master's own "panelPort 0 turns telemetry off" rule is
     * WorkerMaster's; it never reaches this class.)
     */
    public function port(): int
    {
        return $this->boundPort;
    }

    /**
     * @return array<int, resource>
     */
    public function readStreams(): array
    {
        $streams = [];

        if ($this->listener !== null) {
            $streams[(int) $this->listener] = $this->listener;
        }

        foreach ($this->clients as $id => $client) {
            $streams[$id] = $client;
        }

        return $streams;
    }

    /**
     * @return array<int, resource>
     */
    public function writeStreams(): array
    {
        $streams = [];

        foreach ($this->clients as $id => $client) {
            if ($this->outputs[$id] !== '') {
                $streams[$id] = $client;
            }
        }

        return $streams;
    }

    public function owns(int $streamId): bool
    {
        if ($this->listener !== null && (int) $this->listener === $streamId) {
            return true;
        }

        return isset($this->clients[$streamId]);
    }

    /**
     * @param resource $stream
     */
    public function onReadable($stream): void
    {
        if ($this->listener !== null && (int) $stream === (int) $this->listener) {
            $this->accept();

            return;
        }

        $this->readClient($stream);
    }

    /**
     * @param resource $stream
     */
    public function onWritable($stream): void
    {
        $id = (int) $stream;

        if (!isset($this->clients[$id]) || $this->outputs[$id] === '') {
            return;
        }

        $written = @fwrite($stream, $this->outputs[$id]);

        if ($written === false || $written === 0) {
            $this->dropClient($id);

            return;
        }

        $this->outputs[$id] = substr($this->outputs[$id], $written);

        if ($this->outputs[$id] === '' && ($this->closing[$id] ?? false)) {
            $this->dropClient($id);
        }
    }

    /**
     * Appends the current pool aggregate as one SSE event to every open SSE client.
     * Called periodically by the runtime. Lossy: a client whose buffer is already
     * over the cap is dropped rather than grown.
     */
    public function pushSse(int $nowMs): void
    {
        if ($this->sse === []) {
            return;
        }

        $event = 'data: ' . $this->jsonRenderer->render($this->buildAggregate($nowMs)) . "\n\n";

        foreach (array_keys($this->sse) as $id) {
            $this->queue($id, $event);
        }
    }

    /**
     * Drops non-SSE clients that have not sent a complete HTTP request within the
     * read timeout, preventing unauthenticated Slowloris peers from pinning MAX_CLIENTS.
     */
    public function sweepIdleClients(int $nowNs): void
    {
        if ($this->clients === [] || $this->clientReadTimeoutSeconds <= 0) {
            return;
        }

        $timeoutNs = (int) ($this->clientReadTimeoutSeconds * 1_000_000_000);

        foreach ($this->acceptedAtNs as $id => $acceptedNs) {
            if ($this->sse[$id] ?? false) {
                continue;
            }

            if ($nowNs - $acceptedNs >= $timeoutNs) {
                $this->dropClient($id);
            }
        }
    }

    public function stop(): void
    {
        foreach (array_keys($this->clients) as $id) {
            $this->dropClient($id);
        }

        if ($this->listener !== null) {
            fclose($this->listener);

            $this->listener = null;
        }

        $this->boundPort = 0;
    }

    protected function accept(): void
    {
        if ($this->listener === null) {
            return;
        }

        // Drain the whole accept backlog in one pass (the listener is level-triggered);
        // a non-blocking accept returns false once the backlog is empty.
        while (true) {
            $client = @stream_socket_accept($this->listener, 0);

            if ($client === false) {
                return;
            }

            if (count($this->clients) >= self::MAX_CLIENTS) {
                fclose($client);

                return;
            }

            stream_set_blocking($client, false);

            $id = (int) $client;

            $this->clients[$id]      = $client;
            $this->acceptedAtNs[$id] = hrtime(true);
            $this->inputs[$id]       = '';
            $this->outputs[$id]      = '';
        }
    }

    /**
     * @param resource $stream
     */
    protected function readClient($stream): void
    {
        $id    = (int) $stream;
        $chunk = @fread($stream, self::READ_CHUNK_BYTES);

        if ($chunk === false || ($chunk === '' && feof($stream))) {
            $this->dropClient($id);

            return;
        }

        // One request per connection: responses are Connection: close and SSE is a
        // one-shot upgrade. Once handled, ignore any further bytes so a second TCP
        // segment cannot re-parse the same buffered head and queue a duplicate
        // response (or re-emit the SSE headers).
        if ($this->handled[$id] ?? false) {
            return;
        }

        $this->inputs[$id] .= $chunk;

        if (strlen($this->inputs[$id]) > self::MAX_REQUEST_BYTES) {
            $this->dropClient($id);

            return;
        }

        $headerEnd = strpos($this->inputs[$id], "\r\n\r\n");

        if ($headerEnd === false) {
            return;
        }

        $head = substr($this->inputs[$id], 0, $headerEnd);

        $this->handled[$id] = true;
        $this->inputs[$id]  = '';

        $this->handleRequest($id, $head);
    }

    protected function handleRequest(int $id, string $head): void
    {
        $lines     = explode("\r\n", $head);
        $firstLine = $lines[0];
        $parts     = explode(' ', $firstLine);

        $method = $parts[0];
        $target = $parts[1] ?? '';

        $queryStart = strpos($target, '?');
        $path       = $queryStart === false ? $target : substr($target, 0, $queryStart);
        $query      = $queryStart === false ? '' : substr($target, $queryStart + 1);

        if (!$this->authorized($lines, $query)) {
            $this->respond($id, 404, 'text/plain; charset=utf-8', "not found\n");

            return;
        }

        if ($method !== 'GET') {
            $this->respond($id, 405, 'text/plain; charset=utf-8', "method not allowed\n");

            return;
        }

        if ($path === '/events') {
            $this->startSse($id);

            return;
        }

        $nowMs     = $this->nowMs();
        $aggregate = $this->buildAggregate($nowMs);

        if ($path === '/') {
            // Refresh the current URL without embedding the bearer token in the HTML body.
            $body = $this->htmlRenderer->render($aggregate, '');

            $this->respond($id, 200, $this->htmlRenderer->contentType(), $body);

            return;
        }

        if ($path === '/api/stats') {
            $this->respondNegotiated($id, $aggregate, $lines);

            return;
        }

        $this->respond($id, 404, 'text/plain; charset=utf-8', "not found\n");
    }

    /**
     * @param list<string> $headerLines
     */
    protected function respondNegotiated(int $id, Aggregate $aggregate, array $headerLines): void
    {
        $accept = $this->header($headerLines, 'accept');

        if (str_contains($accept, 'application/json')) {
            $this->respond($id, 200, $this->jsonRenderer->contentType(), $this->jsonRenderer->render($aggregate));

            return;
        }

        if (str_contains($accept, 'text/html')) {
            $this->respond($id, 200, $this->htmlRenderer->contentType(), $this->htmlRenderer->render($aggregate));

            return;
        }

        $this->respond($id, 200, $this->prometheusRenderer->contentType(), $this->prometheusRenderer->render($aggregate));
    }

    /**
     * @param list<string> $headerLines
     */
    protected function authorized(array $headerLines, string $query): bool
    {
        if ($this->token === '') {
            return false;
        }

        $authorization = $this->header($headerLines, 'authorization');
        $provided      = '';

        if (stripos($authorization, 'Bearer ') === 0) {
            $provided = substr($authorization, strlen('Bearer '));
        } elseif ($query !== '') {
            parse_str($query, $params);

            $provided = is_string($params['token'] ?? null) ? $params['token'] : '';
        }

        return $provided !== '' && hash_equals($this->token, $provided);
    }

    /**
     * @param list<string> $headerLines
     */
    protected function header(array $headerLines, string $name): string
    {
        $prefix = strtolower($name) . ':';

        foreach ($headerLines as $line) {
            if (str_starts_with(strtolower($line), $prefix)) {
                return trim(substr($line, strlen($prefix)));
            }
        }

        return '';
    }

    protected function startSse(int $id): void
    {
        $this->queue(
            $id,
            "HTTP/1.1 200 OK\r\n"
            . "Content-Type: text/event-stream\r\n"
            . "Cache-Control: no-cache\r\n"
            . "Referrer-Policy: no-referrer\r\n"
            . "X-Content-Type-Options: nosniff\r\n"
            . "Connection: keep-alive\r\n"
            . "\r\n",
        );

        $this->sse[$id] = true;

        $this->queue($id, 'data: ' . $this->jsonRenderer->render($this->buildAggregate($this->nowMs())) . "\n\n");
    }

    protected function respond(int $id, int $status, string $contentType, string $body): void
    {
        $reason = match ($status) {
            200     => 'OK',
            404     => 'Not Found',
            405     => 'Method Not Allowed',
            default => 'OK',
        };

        $response = 'HTTP/1.1 ' . $status . ' ' . $reason . "\r\n"
            . 'Content-Type: ' . $contentType . "\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "Cache-Control: no-store\r\n"
            . "Referrer-Policy: no-referrer\r\n"
            . "X-Content-Type-Options: nosniff\r\n"
            . "X-Frame-Options: DENY\r\n"
            . "Connection: close\r\n"
            . "\r\n"
            . $body;

        $this->closing[$id] = true;

        $this->queue($id, $response);
    }

    protected function queue(int $id, string $data): void
    {
        if (!isset($this->outputs[$id])) {
            return;
        }

        if (strlen($this->outputs[$id]) + strlen($data) > self::MAX_CLIENT_BUFFER_BYTES) {
            // The client cannot keep up: drop it rather than grow the buffer unbounded.
            $this->dropClient($id);

            return;
        }

        $this->outputs[$id] .= $data;
    }

    protected function buildAggregate(int $nowMs): Aggregate
    {
        return $this->aggregator->aggregate(
            storedSnapshots: $this->store->all(),
            name: $this->name,
            nowMs: $nowMs,
            generatedAt: gmdate('c', intdiv($nowMs, 1000)),
            master: $this->masterMetrics->snapshot($nowMs),
            watchdogKills: $this->watchdogCounters->all(),
        );
    }

    protected function nowMs(): int
    {
        return (int) (microtime(true) * 1000);
    }

    protected function dropClient(int $id): void
    {
        if (isset($this->clients[$id])) {
            fclose($this->clients[$id]);
        }

        unset(
            $this->clients[$id],
            $this->acceptedAtNs[$id],
            $this->inputs[$id],
            $this->outputs[$id],
            $this->sse[$id],
            $this->handled[$id],
            $this->closing[$id],
        );
    }

    protected function log(string $message): void
    {
        if ($this->logError !== null) {
            ($this->logError)($message);
        }
    }
}
