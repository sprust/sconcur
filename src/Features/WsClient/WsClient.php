<?php

declare(strict_types=1);

namespace SConcur\Features\WsClient;

use SConcur\Exceptions\FlowStoppedException;
use SConcur\Exceptions\UnexpectedResponseFormatException;
use SConcur\Exceptions\WsClient\WsClientConnectException;
use SConcur\Features\FeatureExecutor;
use SConcur\Features\WsClient\Dto\Connection;
use SConcur\Features\WsClient\Payloads\ConnectPayload;
use SConcur\Features\WsClient\Payloads\ConnectPayloadParameters;
use SensitiveParameter;
use Throwable;

/**
 * Asynchronous WebSocket client — the dial-side mirror of WsServer. The whole network
 * round-trip (dial, upgrade handshake, read, write) lives in the extension; connect()
 * runs there while the calling coroutine suspends, so many connections fan out
 * concurrently. Outside a WaitGroup the same call works synchronously.
 *
 * connect() returns a long-lived Connection the caller drives itself: read() pulls
 * inbound messages, write() pushes messages (text or binary), close() ends it. See
 * docs/websocket-client.md.
 */
readonly class WsClient
{
    public function __construct(
        protected WsClientOptions $options = new WsClientOptions(),
    ) {
    }

    /**
     * Dials the remote ws:// URL (e.g. "ws://127.0.0.1:9200/") and returns an open
     * Connection. Throws WsClientConnectException on a dial/handshake failure (connection
     * refused, DNS failure, connect timeout, rejected upgrade).
     */
    public function connect(#[SensitiveParameter] string $url): Connection
    {
        try {
            $result = FeatureExecutor::exec(
                payload: new ConnectPayload(
                    new ConnectPayloadParameters(
                        address: $url,
                        connectTimeoutMs: $this->options->connectTimeoutMs,
                        readTimeoutMs: $this->options->readTimeoutMs,
                        writeTimeoutMs: $this->options->writeTimeoutMs,
                        maxMessageBytes: $this->options->maxMessageBytes,
                        subprotocols: $this->options->subprotocols,
                    ),
                ),
            );
        } catch (FlowStoppedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new WsClientConnectException(
                message: 'Failed to connect to ' . self::redactUrl($url) . ': ' . $exception->getMessage(),
                previous: $exception,
            );
        }

        if (!is_array($result->payload)) {
            throw new UnexpectedResponseFormatException(
                message: 'The WebSocket client connect result is not a map.',
            );
        }

        /** @var array<string, mixed> $meta */
        $meta = $result->payload;

        return new Connection(
            id: (string) ($meta['cid'] ?? ''),
            remoteAddr: (string) ($meta['ra'] ?? ''),
            localAddr: (string) ($meta['la'] ?? ''),
            inboundKey: $result->key,
            subprotocol: (string) ($meta['su'] ?? ''),
        );
    }

    /**
     * Strips userinfo and query parameters so tokens or passwords embedded in a
     * WebSocket URL do not leak into exception messages or logs.
     */
    protected static function redactUrl(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || !isset($parts['host'])) {
            return '<ws-url>';
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $port   = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path   = $parts['path'] ?? '';

        return $scheme . $parts['host'] . $port . $path;
    }
}
