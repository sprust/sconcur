<?php

declare(strict_types=1);

namespace SConcur\Features\HttpClient;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use SConcur\Exceptions\FlowStoppedException;
use SConcur\Exceptions\HttpClient\DownloadException;
use SConcur\Exceptions\HttpClient\HttpClientException;
use SConcur\Exceptions\HttpClient\NetworkException;
use SConcur\Exceptions\HttpClient\RequestException;
use SConcur\Dto\TaskResultDto;
use SConcur\Exceptions\UnexpectedResponseFormatException;
use SConcur\Features\FeatureExecutor;
use SConcur\Features\HttpClient\Dto\DownloadResult;
use SConcur\Features\HttpClient\Dto\ResponseBodyStream;
use SConcur\Features\HttpClient\Payloads\RequestPayload;
use SConcur\Features\HttpClient\Payloads\RequestPayloadParameters;
use SConcur\Features\HttpClient\Payloads\UploadChunkPayload;
use SConcur\Features\HttpClient\Payloads\UploadEndPayload;
use SConcur\State;
use Throwable;

/**
 * Asynchronous, streaming PSR-18 HTTP client. The whole network round-trip (DNS,
 * connect, TLS, send, read) lives in the extension; the request runs there while
 * the calling coroutine suspends, so dozens of requests fan out concurrently.
 * Outside a WaitGroup the same call works synchronously.
 *
 * The response body is a streaming ResponseBodyStream — it is never buffered whole
 * in the extension. See docs/http-client.md.
 */
readonly class HttpClient implements ClientInterface
{
    /** Error-class markers the extension side prefixes onto its error payloads. */
    protected const string NETWORK_MARKER = 'net:';
    protected const string REQUEST_MARKER = 'req:';

    /** What download() sends as $bufferSizeBytes when none is given; the extension ignores it. */
    protected const int DEFAULT_DOWNLOAD_BUFFER_SIZE_BYTES = 65_536;

    public function __construct(
        protected ResponseFactoryInterface $responseFactory,
        protected HttpClientOptions $options = new HttpClientOptions(),
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        try {
            $result = $this->options->streamRequestBody
                ? $this->sendStreaming($request)
                : FeatureExecutor::exec(
                    payload: $this->buildPayload(
                        request: $request,
                        body: (string) $request->getBody(),
                        streamBody: false,
                        requestId: '',
                    ),
                );
        } catch (FlowStoppedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->toClientException(
                exception: $exception,
                request: $request,
            );
        }

        return $this->buildResponse($result);
    }

    /**
     * Downloads the response body straight into a file on the extension side: the body is
     * copied inside the extension and never crosses into PHP, so memory
     * stays constant for any size and there are no per-chunk round-trips. Inside a
     * WaitGroup many downloads fan out concurrently; outside it works synchronously.
     *
     * Only a 2xx response is written. A non-2xx response, or a transport/file error,
     * throws a DownloadException (its getStatusCode() carries the status for a
     * non-2xx). $bufferSizeBytes is accepted and not applied: the body arrives as
     * buffers the transport has already sized.
     *
     * The downloaded size is DownloadResult::$filesizeBytes (the bytes actually written);
     * the returned headers are exactly what the server sent.
     */
    public function download(
        RequestInterface $request,
        string $path,
        DownloadFileMode $mode = DownloadFileMode::Replace,
        int $bufferSizeBytes = self::DEFAULT_DOWNLOAD_BUFFER_SIZE_BYTES,
        int $perm = 0644,
    ): DownloadResult {
        try {
            $result = FeatureExecutor::exec(
                payload: $this->buildPayload(
                    request: $request,
                    body: (string) $request->getBody(),
                    streamBody: false,
                    requestId: '',
                    sinkPath: $path,
                    sinkMode: $mode->value,
                    sinkPerm: $perm,
                    downloadBufferSizeBytes: $bufferSizeBytes,
                ),
            );
        } catch (FlowStoppedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new DownloadException(
                message: $exception->getMessage(),
                statusCode: null,
                previous: $exception,
            );
        }

        $meta = self::meta($result);

        $statusCode = (int) ($meta['st'] ?? 0);

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new DownloadException(
                message: "Download failed with HTTP status $statusCode.",
                statusCode: $statusCode,
            );
        }

        return new DownloadResult(
            statusCode: $statusCode,
            headers: $this->normalizeHeaders($meta['hd'] ?? []),
            filesizeBytes: (int) ($meta['n'] ?? 0),
            executionMs: $result->executionMs,
        );
    }

    /**
     * Streams the request body to the extension in chunks instead of buffering it whole: open
     * the request (the extension starts the round-trip with a pipe as its body), push the body
     * chunk by chunk (each write blocks until the extension consumes it — backpressure), end
     * the body, then pull the response metadata. Mirrors the HTTP-server's write
     * commands in reverse.
     */
    protected function sendStreaming(RequestInterface $request): TaskResultDto
    {
        $requestId = uniqid('up_', more_entropy: true);

        $open = FeatureExecutor::exec(
            payload: $this->buildPayload(
                request: $request,
                body: '',
                streamBody: true,
                requestId: $requestId,
            ),
        );

        try {
            $body = $request->getBody();

            if ($body->isSeekable()) {
                $body->rewind();
            }

            while (!$body->eof()) {
                $chunk = $body->read($this->options->chunkSize);

                // Stop on an empty read, mirroring Guzzle's own stream-copy idiom
                // (Utils::copyToStream): the eof() guard above ends the loop normally.
                if ($chunk === '') {
                    break;
                }

                FeatureExecutor::exec(
                    payload: new UploadChunkPayload(
                        requestId: $requestId,
                        body: $chunk,
                    ),
                );
            }

            FeatureExecutor::exec(payload: new UploadEndPayload($requestId));

            // The response status+headers are only known once the body is fully sent.
            return FeatureExecutor::next(taskKey: $open->key);
        } catch (Throwable $exception) {
            // A failure mid-upload (e.g. the connection dropped) skips the final
            // next() that would have released the open request's flow; release it
            // here so a streamed upload error leaves no dangling task (sync path;
            // no-op in async, where the coroutine's flow is reaped on unwind).
            State::releaseSyncTaskFlow($open->key);

            throw $exception;
        }
    }

    protected function buildResponse(TaskResultDto $result): ResponseInterface
    {
        $meta = self::meta($result);

        $response = $this->responseFactory->createResponse((int) ($meta['st'] ?? 200));

        foreach ($this->normalizeHeaders($meta['hd'] ?? []) as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        $contentLength = (int) ($meta['cl'] ?? -1);

        $body = new ResponseBodyStream(
            firstChunk: (string) ($meta['b'] ?? ''),
            bodyKey: $result->hasNext ? $result->key : '',
            size: $contentLength >= 0 ? $contentLength : null,
            throwOnToStringError: $this->options->throwOnToStringError,
        );

        return $response->withBody($body);
    }

    protected function buildPayload(
        RequestInterface $request,
        string $body,
        bool $streamBody,
        string $requestId,
        string $sinkPath = '',
        string $sinkMode = '',
        int $sinkPerm = 0,
        int $downloadBufferSizeBytes = 0,
    ): RequestPayload {
        return new RequestPayload(
            new RequestPayloadParameters(
                method: $request->getMethod(),
                url: (string) $request->getUri(),
                headers: $request->getHeaders(),
                body: $body,
                streamBody: $streamBody,
                requestId: $requestId,
                requestTimeoutMs: $this->options->requestTimeoutMs,
                connectTimeoutMs: $this->options->connectTimeoutMs,
                responseHeaderTimeoutMs: $this->options->responseHeaderTimeoutMs,
                maxResponseBody: $this->options->maxResponseBody,
                followRedirects: $this->options->followRedirects,
                maxRedirects: $this->options->maxRedirects,
                chunkSize: $this->options->chunkSize,
                verifyTls: $this->options->verifyTls,
                maxIdleConns: $this->options->maxIdleConns,
                maxIdleConnsPerHost: $this->options->maxIdleConnsPerHost,
                idleConnTimeoutMs: $this->options->idleConnTimeoutMs,
                tlsHandshakeTimeoutMs: $this->options->tlsHandshakeTimeoutMs,
                sinkPath: $sinkPath,
                sinkMode: $sinkMode,
                sinkPerm: $sinkPerm,
                downloadBufferSizeBytes: $downloadBufferSizeBytes,
            ),
        );
    }

    /**
     * The response meta the core built, or a loud failure: anything but an array
     * here is a protocol bug, not a response.
     *
     * @return array<string, mixed>
     */
    protected static function meta(TaskResultDto $result): array
    {
        if (!is_array($result->payload)) {
            throw new UnexpectedResponseFormatException(
                message: 'The HTTP client result is not a map.',
            );
        }

        return $result->payload;
    }

    /**
     * Normalizes the header map the core built to array<string, array<int, string>>,
     * whatever shape a value came in.
     *
     * @return array<string, array<int, string>>
     */
    protected function normalizeHeaders(mixed $headers): array
    {
        $normalized = [];

        foreach ((array) $headers as $name => $values) {
            $normalized[(string) $name] = array_values((array) $values);
        }

        return $normalized;
    }

    /**
     * Maps an extension failure to the right PSR-18 exception by the marker the extension side
     * prefixed onto the error payload (net/req), defaulting to a generic
     * client error. The marker may sit on a wrapped exception, so the whole chain
     * is inspected.
     */
    protected function toClientException(Throwable $exception, RequestInterface $request): ClientExceptionInterface
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();

            if (str_starts_with($message, self::NETWORK_MARKER)) {
                return new NetworkException(
                    request: $request,
                    message: $message,
                    previous: $exception,
                );
            }

            if (str_starts_with($message, self::REQUEST_MARKER)) {
                return new RequestException(
                    request: $request,
                    message: $message,
                    previous: $exception,
                );
            }
        }

        return new HttpClientException(
            message: $exception->getMessage(),
            code: 0,
            previous: $exception,
        );
    }
}
