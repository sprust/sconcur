<?php

declare(strict_types=1);

namespace SConcur\Features\HttpServer;

use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use SConcur\Connection\Extension;
use SConcur\Exceptions\FlowStoppedException;
use SConcur\Exceptions\HttpServer\InvalidHandlerResponseException;
use SConcur\Exceptions\HttpServer\InvalidRequestException;
use SConcur\Exceptions\HttpServer\RequestBodyTooLargeException;
use SConcur\Features\FeatureExecutor;
use SConcur\Features\HttpServer\Dto\LazyHeadersRequest;
use SConcur\Features\HttpServer\Dto\RequestBody;
use SConcur\Features\HttpServer\Dto\RequestBodyStream;
use SConcur\Features\HttpServer\Payloads\RespondPayload;
use SConcur\Features\HttpServer\Payloads\ServePayload;
use SConcur\Features\Server\ServerRuntimeSupportTrait;
use SConcur\Features\Server\StopRequest;
use SConcur\Scheduler\Scheduler;
use Throwable;

/**
 * HTTP server: the network lives in the extension, each accepted request is
 * streamed back as a result and handled in its own coroutine (spawn-on-request).
 *
 * The public surface is PSR-7: the handler receives a ServerRequestInterface and
 * returns a ResponseInterface (built by the caller's own PSR-17 implementation, so
 * the library stays implementation-agnostic — the mirror of the PSR-18 HttpClient).
 * Streaming responses (chunked / SSE) are expressed by returning a response whose
 * body is a lazy StreamInterface of unknown size; the framework drains it chunk by
 * chunk with write backpressure. See docs/http-server.md.
 */
readonly class HttpServer
{
    use ServerRuntimeSupportTrait;

    /** Read granularity used when draining a streamed (unknown-length) response body. */
    private const int RESPONSE_STREAM_CHUNK_SIZE = 65_536;

    /**
     * @param ServerRequestFactoryInterface                                       $serverRequestFactory PSR-17 factory used to
     *                                                                                                  build the ServerRequestInterface handed to the handler.
     * @param ResponseFactoryInterface                                            $responseFactory      PSR-17 factory used to build
     *                                                                                                  the fallback 413/500 responses (and any error response).
     * @param int                                                                 $maxRequestBody       request body read limit, in bytes
     * @param int                                                                 $maxConcurrency       max requests handled at once (0 = unlimited).
     *                                                                                                  Bounds extension tasks, buffered request bodies (memory) and request
     *                                                                                                  coroutines; excess connections wait for a free slot. Set it to
     *                                                                                                  cap resource use under load.
     * @param int                                                                 $handlerTimeoutMs     max total time to handle a request, including a streamed
     *                                                                                                  response, before it is cut off and the slot freed (default 60s;
     *                                                                                                  0 disables). If nothing was written yet the client gets a 504;
     *                                                                                                  mid-stream the response is aborted (status is already on the wire).
     *                                                                                                  The PHP handler is unwound at the same deadline rather than left
     *                                                                                                  to finish work nobody will read — with preemption armed
     *                                                                                                  (preemptionQuantumMs above 0) that reaches a CPU-bound handler too.
     * @param int                                                                 $maxRequests          stop the server after it has handled this many requests
     *                                                                                                  (0 = unlimited). Meant against handler memory leaks: once the
     *                                                                                                  count is reached the server shuts down gracefully (closes the
     *                                                                                                  listener first, drains in-flight, exits cleanly) so a master /
     *                                                                                                  supervisor can respawn a fresh process. Reuses the graceful-
     *                                                                                                  shutdown path: the limiting request is dispatched and drained
     *                                                                                                  like any in-flight one, and so is one that reaches an open
     *                                                                                                  connection during the drain (see docs/http-server.md). Under a worker
     *                                                                                                  master each worker stops at a number drawn between it and half
     *                                                                                                  again as many, so a pool does not restart as one
     *                                                                                                  (Scheduler::spreadLimit(), docs/worker-master.md).
     * @param string                                                              $address              "host:port" to listen on. Bound with SO_REUSEPORT, always: the
     *                                                                                                  workers of a pool each bind the port, and the kernel spreads
     *                                                                                                  connections over them (Linux). A second process on the port shares it
     *                                                                                                  rather than failing to bind.
     * @param null|Closure(Throwable, ServerRequestInterface): ?ResponseInterface $onError              observes a handler
     *                                                                                                  failure (exception or a non-ResponseInterface return). It may return a
     *                                                                                                  ResponseInterface to send instead of the default 500; returning null (or
     *                                                                                                  being absent) falls back to a bare 500. Lets the caller log/trace
     *                                                                                                  otherwise-swallowed errors.
     * @param null|int                                                            $masterPid            if set, the server self-terminates (graceful shutdown) once it is
     *                                                                                                  no longer a child of this pid — i.e. its WorkerMaster died — so an
     *                                                                                                  orphaned worker drains and exits instead of holding the port. Null
     *                                                                                                  (default): the master that forked this worker (WorkerContext), or
     *                                                                                                  none outside a master.
     * @param null|string                                                         $telemetrySocket      unix socket of the stats collector the worker pushes snapshots
     *                                                                                                  to; empty = push off. Best-effort and lossy: an absent collector
     *                                                                                                  never affects serving. Null (default): SCONCUR_TELEMETRY_SOCKET,
     *                                                                                                  which a WorkerMaster sets for its workers when telemetry is on.
     * @param null|string                                                         $serverName           labels the pushed snapshot — the pool scope the collector
     *                                                                                                  aggregates by. Null (default): SCONCUR_SERVER_NAME, which a
     *                                                                                                  WorkerMaster sets for its workers, or "sconcur-server".
     * @param null|int                                                            $telemetryIntervalMs  snapshot sample/push cadence in ms (0 = the default). Null
     *                                                                                                  (default): SCONCUR_TELEMETRY_INTERVAL_MS, or the default.
     * @param int                                                                 $preemptionQuantumMs  automatic-preemption quantum: while serving, the extension
     *                                                                                                  interrupts the VM every quantum and parks the running handler
     *                                                                                                  coroutine, so a CPU-bound handler cannot starve the other
     *                                                                                                  in-flight requests (see docs/http-server.md). Off by default
     *                                                                                                  (0): with it on, a neighbour can run between any two statements
     *                                                                                                  of a handler, and the json_last_error()/error_get_last()/ob_*
     *                                                                                                  kind of process-wide state stops being the handler's own
     *                                                                                                  (see docs/coroutine-switching.md).
     *
     * Defaults mirror the extension's defaults.
     */
    public function __construct(
        protected ServerRequestFactoryInterface $serverRequestFactory,
        protected ResponseFactoryInterface $responseFactory,
        protected string $address = '0.0.0.0:7832',
        protected int $readHeaderTimeoutMs = 10_000,
        protected int $readTimeoutMs = 30_000,
        protected int $writeTimeoutMs = 30_000,
        protected int $idleTimeoutMs = 60_000,
        protected int $shutdownTimeoutMs = 10_000,
        protected int $maxRequestBody = 10_485_760,
        protected int $maxConcurrency = 0,
        protected int $handlerTimeoutMs = 60_000,
        protected int $maxRequests = 0,
        protected ?Closure $onError = null,
        protected ?int $masterPid = null,
        protected ?string $telemetrySocket = null,
        protected ?string $serverName = null,
        protected ?int $telemetryIntervalMs = null,
        protected int $preemptionQuantumMs = 0,
    ) {
    }

    /**
     * Create a new server from command line arguments. The PSR-17 factories are
     * supplied by the caller (argv only carries scalar tuning options).
     *
     * @param array<int, string>                                                  $argv    Command line arguments.
     * @param null|Closure(Throwable, ServerRequestInterface): ?ResponseInterface $onError Error handler.
     */
    public static function fromArgs(
        array $argv,
        ServerRequestFactoryInterface $serverRequestFactory,
        ResponseFactoryInterface $responseFactory,
        ?Closure $onError = null,
    ): HttpServer {
        $overrides = self::parseArgs($argv);

        if ($onError !== null) {
            $overrides['onError'] = $onError;
        }

        $overrides['serverRequestFactory'] = $serverRequestFactory;
        $overrides['responseFactory']      = $responseFactory;

        return new HttpServer(...$overrides);
    }

    /**
     * Starts the listener and serves forever (until the flow is stopped or a
     * shutdown signal arrives). The handler receives a ServerRequestInterface and
     * must return a ResponseInterface; it runs in its own coroutine, so it may issue
     * concurrent async calls (Mongodb, Sleeper, ...).
     *
     * @param Closure(ServerRequestInterface): ResponseInterface $handler
     */
    public function serve(Closure $handler): void
    {
        $flowKey = uniqid('http_', more_entropy: true);

        // Watched before the listener opens, so a signal arriving during startup is not the
        // one that gets lost.
        $stopRequest = StopRequest::watch($this->masterPid);

        try {
            $runningTask = Extension::get()->push(
                flowKey: $flowKey,
                payload: new ServePayload(
                    address: $this->address,
                    readHeaderTimeoutMs: $this->readHeaderTimeoutMs,
                    readTimeoutMs: $this->readTimeoutMs,
                    writeTimeoutMs: $this->writeTimeoutMs,
                    idleTimeoutMs: $this->idleTimeoutMs,
                    shutdownTimeoutMs: $this->shutdownTimeoutMs,
                    maxRequestBody: $this->maxRequestBody,
                    maxConcurrency: $this->maxConcurrency,
                    handlerTimeoutMs: $this->handlerTimeoutMs,
                    telemetrySocket: $this->telemetrySocket ?? self::fromEnvironment('SCONCUR_TELEMETRY_SOCKET'),
                    serverName: $this->serverName ?? self::fromEnvironment('SCONCUR_SERVER_NAME', 'sconcur-server'),
                    telemetryIntervalMs: $this->telemetryIntervalMs
                        ?? (int) self::fromEnvironment('SCONCUR_TELEMETRY_INTERVAL_MS', '0'),
                ),
            );

            self::logServerEvent(
                sprintf(
                    'sconcur http server listening on %s pid=%d version=%s maxConcurrency=%d maxRequests=%d',
                    $this->address,
                    getmypid(),
                    Extension::REQUIRED_EXTENSION_VERSION,
                    $this->maxConcurrency,
                    $this->maxRequests,
                ),
            );

            $onError              = $this->onError;
            $serverRequestFactory = $this->serverRequestFactory;
            $responseFactory      = $this->responseFactory;

            Scheduler::get()->serve(
                serverFlowKey: $flowKey,
                serverTaskKey: $runningTask->key,
                maxRequests: $this->maxRequests,
                onRequest: static function (array $payload) use (
                    $handler,
                    $onError,
                    $serverRequestFactory,
                    $responseFactory,
                ): void {
                    self::handle(
                        handler: $handler,
                        onError: $onError,
                        serverRequestFactory: $serverRequestFactory,
                        responseFactory: $responseFactory,
                        data: $payload,
                    );
                },
                // A shutdown signal, or this worker orphaned: its WorkerMaster is gone.
                shouldStop: $stopRequest->isRequested(...),
                onDrainStart: static function () use ($flowKey): void {
                    // Leave the SO_REUSEPORT group early: stop accepting so new
                    // connections go to sibling processes, then drain in-flight.
                    Extension::get()->httpStopAccepting($flowKey);
                },
                onShutdownStep: static function (string $step): void {
                    self::logServerEvent('sconcur http server shutdown: ' . $step);
                },
                preemptionQuantumMs: $this->preemptionQuantumMs,
                handlerTimeoutMs: $this->handlerTimeoutMs,
                // The core ends the stream once every connection has written its last
                // response and closed (or shutdownTimeoutMs has passed), so the worker
                // does not leave while a response is still on its way out.
                drainsToStreamEnd: true,
            );
        } finally {
            $stopRequest->release();
        }
    }

    /**
     * Runs inside a spawned coroutine: decode the request, resolve the handler's
     * result, then send it back to the extension. A response of known size is one atomic write;
     * a response whose body is a streaming, unknown-size StreamInterface is driven
     * head/chunk/end. Resolution is guarded so the connection is always answered — a
     * handler that throws or returns the wrong type still gets a 500 instead of
     * hanging the client until a timeout.
     *
     * @param Closure(ServerRequestInterface): ResponseInterface                  $handler
     * @param null|Closure(Throwable, ServerRequestInterface): ?ResponseInterface $onError
     * @param array<string, mixed>                                                $data    the request event the core built
     */
    private static function handle(
        Closure $handler,
        ?Closure $onError,
        ServerRequestFactoryInterface $serverRequestFactory,
        ResponseFactoryInterface $responseFactory,
        array $data,
    ): void {
        try {
            [$requestId, $request] = self::decodeRequest(
                serverRequestFactory: $serverRequestFactory,
                data: $data,
            );
        } catch (FlowStoppedException $exception) {
            throw $exception;
        } catch (Throwable) {
            $requestId = (string) ($data['rid'] ?? '');

            if ($requestId !== '') {
                FeatureExecutor::execNoResult(
                    payload: RespondPayload::full(
                        requestId: $requestId,
                        status: 400,
                        headers: ['Content-Type' => ['text/plain; charset=utf-8']],
                        body: 'Bad Request',
                    ),
                );
            }

            return;
        }

        $response = self::resolveResponse(
            handler: $handler,
            onError: $onError,
            responseFactory: $responseFactory,
            request: $request,
        );

        $body = $response->getBody();

        // The access log is written on the extension side (ext/src/features/httpserver/server.rs),
        // so the per-request hot path here makes no extra PHP->extension crossing for it.
        //
        // A known-size body is sent whole in one write; an unknown-size (null) body
        // is a streaming StreamInterface, drained chunk by chunk with backpressure.
        //
        // The full write is fire-and-forget (execNoResult): the coroutine ends
        // right after it, a write failure was already invisible to the handler
        // (the groupless spawn drops it), so awaiting the result only cost a
        // park/wake round-trip per request.
        if ($body->getSize() !== null) {
            try {
                $bodyContent = $body->__toString();
            } catch (FlowStoppedException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                $fallback = self::handleError($onError, $responseFactory, $exception, $request);
                $response = $fallback;

                try {
                    $bodyContent = $fallback->getBody()->__toString();
                } catch (FlowStoppedException $stopped) {
                    throw $stopped;
                } catch (Throwable) {
                    $response    = self::plainResponse($responseFactory, 500, 'Internal Server Error');
                    $bodyContent = 'Internal Server Error';
                }
            }

            FeatureExecutor::execNoResult(
                payload: RespondPayload::full(
                    requestId: $requestId,
                    status: $response->getStatusCode(),
                    headers: $response->getHeaders(),
                    body: $bodyContent,
                ),
            );
        } else {
            self::stream(
                requestId: $requestId,
                request: $request,
                response: $response,
                onError: $onError,
            );
        }
    }

    /**
     * Drives a streamed response: send the head, drain the body StreamInterface
     * (each read() pushed as a flushed chunk), then always end the stream. Once the
     * head is on the wire the status can no longer change, so a failure while reading
     * the body is only reported to $onError, not turned into a 500.
     *
     * @param null|Closure(Throwable, ServerRequestInterface): ?ResponseInterface $onError
     */
    private static function stream(
        string $requestId,
        ServerRequestInterface $request,
        ResponseInterface $response,
        ?Closure $onError,
    ): void {
        FeatureExecutor::exec(
            payload: RespondPayload::head(
                requestId: $requestId,
                status: $response->getStatusCode(),
                headers: $response->getHeaders(),
            ),
        );

        $body = $response->getBody();

        try {
            while (($chunk = $body->read(self::RESPONSE_STREAM_CHUNK_SIZE)) !== '') {
                FeatureExecutor::exec(
                    payload: RespondPayload::chunk($requestId, $chunk),
                );
            }
        } catch (FlowStoppedException $exception) {
            // The handler was unwound on purpose — it ran past handlerTimeoutMs, or the
            // server is shutting down. onError is for failures, and a stop is not one:
            // resolveResponse passes it on for the same reason, and telling the hook here
            // would report a bug where the runtime did exactly what it was asked to. The
            // stream is still ended in the finally below.
            throw $exception;
        } catch (Throwable $exception) {
            self::notifyOnError($onError, $exception, $request);
        } finally {
            try {
                if (FeatureExecutor::canAwait()) {
                    FeatureExecutor::exec(
                        payload: RespondPayload::end($requestId),
                    );
                } else {
                    FeatureExecutor::execDetached(
                        payload: RespondPayload::end($requestId),
                    );
                }
            } catch (Throwable) {
                // Best-effort stream teardown: if the connection is already gone
                // (aborted/timed out) the end write fails — nothing left to do, and
                // it must not mask the original failure or skip the access log.
            }
        }
    }

    /**
     * Turns the request event the extension's server emits (payloads.RequestEvent) into
     * a PSR-7 ServerRequestInterface, returning it together with the request id used
     * to address the response. The body, which the extension already read whole, is
     * wrapped in a one-shot RequestBodyStream.
     *
     * @param array<string, mixed> $data the request event the core built
     *
     * @return array{0: string, 1: ServerRequestInterface}
     */
    private static function decodeRequest(
        ServerRequestFactoryInterface $serverRequestFactory,
        array $data,
    ): array {
        $requestId  = (string) ($data['rid'] ?? '');
        $method     = (string) ($data['mt'] ?? '');
        $path       = (string) ($data['pt'] ?? '');
        $query      = (string) ($data['qr'] ?? '');
        $host       = (string) ($data['ho'] ?? '');
        $proto      = (string) ($data['pr'] ?? '');
        $remoteAddr = (string) ($data['ra'] ?? '');

        if ($host !== '' && preg_match('/[\x00-\x20\x7f@\/?#\\\\]/', $host) === 1) {
            throw new InvalidRequestException(sprintf('Invalid Host header: %s', $host));
        }

        $asteriskTarget = $path === '*';
        $uriPath        = ($path === '' || $asteriskTarget) ? '/' : $path;

        if ($uriPath[0] !== '/') {
            $uriPath = '/' . $uriPath;
        }

        $uri = 'http://' . ($host !== '' ? $host : 'localhost') . $uriPath;

        if ($query !== '') {
            $uri .= '?' . $query;
        }

        $request = $serverRequestFactory->createServerRequest(
            $method,
            $uri,
            self::serverParams(
                method: $method,
                path: $path,
                query: $query,
                host: $host,
                proto: $proto,
                remoteAddr: $remoteAddr,
            ),
        );

        if ($asteriskTarget) {
            $request = $request->withRequestTarget('*');
        }

        $protocolVersion = str_starts_with($proto, 'HTTP/') ? substr($proto, 5) : $proto;

        // PSR-7 withers clone the request; skip the clone when the factory's
        // default already matches (HTTP/1.1 — the overwhelmingly common case).
        if ($protocolVersion !== '' && $request->getProtocolVersion() !== $protocolVersion) {
            $request = $request->withProtocolVersion($protocolVersion);
        }

        $request = $request->withBody(
            new RequestBodyStream(
                new RequestBody(
                    firstChunk: (string) ($data['bd'] ?? ''),
                    bodyKey: (string) ($data['bk'] ?? ''),
                ),
            ),
        );

        // The headers and the query string are handed over unapplied: setting
        // seven headers costs 4.17 us of the 7.75 one decode takes, and parsing
        // a query string another 1.9, while a handler that dispatches on the
        // method and the path reads 0.12 of it (`make bench-request`). The map is
        // normalized to name => list of strings here rather than on first use —
        // that part is cheap and keeps the deferral a pure postponement.
        $headers = [];

        foreach ((array) ($data['hd'] ?? []) as $name => $values) {
            $headers[(string) $name] = array_values((array) $values);
        }

        return [
            $requestId,
            new LazyHeadersRequest(
                request: $request,
                pendingHeaders: $headers,
                pendingQuery: $query === '' ? null : $query,
            ),
        ];
    }

    /**
     * Builds the SAPI-style server parameters exposed via getServerParams().
     *
     * @return array<string, string>
     */
    private static function serverParams(
        string $method,
        string $path,
        string $query,
        string $host,
        string $proto,
        string $remoteAddr,
    ): array {
        $lastColon  = strrpos($remoteAddr, ':');
        $remoteHost = $lastColon === false ? $remoteAddr : substr($remoteAddr, 0, $lastColon);
        $remotePort = $lastColon === false ? '' : substr($remoteAddr, $lastColon + 1);

        return [
            'REQUEST_METHOD'  => $method,
            'REQUEST_URI'     => $path . ($query !== '' ? '?' . $query : ''),
            'QUERY_STRING'    => $query,
            'SERVER_PROTOCOL' => $proto !== '' ? $proto : 'HTTP/1.1',
            'HTTP_HOST'       => $host,
            'REMOTE_ADDR'     => $remoteHost,
            'REMOTE_PORT'     => $remotePort,
        ];
    }

    /**
     * Calls the handler and validates its result. Any throwable — or a result that
     * is not a ResponseInterface — is reported to $onError (if given) and turned into
     * a 500. A body-too-large failure becomes a 413.
     *
     * $handler is typed as a bare Closure here on purpose: PHP does not enforce a
     * closure's declared return type at runtime, so the instanceof guard below is a
     * real check, not dead code.
     *
     * @param null|Closure(Throwable, ServerRequestInterface): ?ResponseInterface $onError
     */
    private static function resolveResponse(
        Closure $handler,
        ?Closure $onError,
        ResponseFactoryInterface $responseFactory,
        ServerRequestInterface $request,
    ): ResponseInterface {
        try {
            $response = $handler($request);

            if (!$response instanceof ResponseInterface) {
                throw new InvalidHandlerResponseException(
                    message: sprintf(
                        'HTTP handler must return %s, got %s.',
                        ResponseInterface::class,
                        get_debug_type($response),
                    ),
                );
            }

            return $response;
        } catch (FlowStoppedException $exception) {
            // The handler was unwound on purpose — it ran past handlerTimeoutMs, or the
            // server is shutting down. Turning that into a 500 would answer a request the
            // extension side has already answered with a 504, and would finish work whose whole
            // point was to stop: the unwind is passed on, as the project's rule requires.
            throw $exception;
        } catch (RequestBodyTooLargeException $exception) {
            // The body exceeded maxRequestBody mid-read and the response has not
            // started: answer 413 rather than a generic 500.
            self::notifyOnError($onError, $exception, $request);

            return self::plainResponse(
                responseFactory: $responseFactory,
                status: 413,
                body: 'Payload Too Large',
            );
        } catch (Throwable $exception) {
            return self::handleError(
                onError: $onError,
                responseFactory: $responseFactory,
                exception: $exception,
                request: $request,
            );
        }
    }

    /**
     * Builds the error response: let $onError observe the failure (and optionally
     * supply its own ResponseInterface); fall back to a bare 500 if it is absent,
     * returns null, or itself throws.
     *
     * @param null|Closure(Throwable, ServerRequestInterface): ?ResponseInterface $onError
     */
    private static function handleError(
        ?Closure $onError,
        ResponseFactoryInterface $responseFactory,
        Throwable $exception,
        ServerRequestInterface $request,
    ): ResponseInterface {
        if ($onError !== null) {
            try {
                $custom = $onError($exception, $request);

                if ($custom instanceof ResponseInterface) {
                    return $custom;
                }
            } catch (FlowStoppedException $stopped) {
                throw $stopped;
            } catch (Throwable) {
                // The error hook itself failed: still answer the client with a 500.
            }
        }

        return self::plainResponse(
            responseFactory: $responseFactory,
            status: 500,
            body: 'Internal Server Error',
        );
    }

    /**
     * Builds a plain text/* response (the 413/500 fallbacks) via the caller's PSR-17
     * factory, writing the body into the factory-provided stream.
     */
    private static function plainResponse(
        ResponseFactoryInterface $responseFactory,
        int $status,
        string $body,
    ): ResponseInterface {
        $response = $responseFactory->createResponse($status);

        $response->getBody()->write($body);

        return $response;
    }

    /**
     * Reports a failure to $onError for observability, swallowing anything the hook
     * itself throws. Used on the streaming path where the head is already sent and
     * the hook's return value cannot be applied.
     *
     * @param null|Closure(Throwable, ServerRequestInterface): ?ResponseInterface $onError
     */
    private static function notifyOnError(
        ?Closure $onError,
        Throwable $exception,
        ServerRequestInterface $request,
    ): void {
        if ($onError === null) {
            return;
        }

        try {
            $onError($exception, $request);
        } catch (FlowStoppedException $stopped) {
            throw $stopped;
        } catch (Throwable) {
            // Observability only: a failing hook must not break stream teardown.
        }
    }
}
