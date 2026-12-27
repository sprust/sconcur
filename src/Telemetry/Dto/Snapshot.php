<?php

declare(strict_types=1);

namespace SConcur\Telemetry\Dto;

/**
 * One worker's statistics as pushed over the telemetry socket (the "s" field of a
 * snapshot frame). Exactly one workload section is set: requests (HTTP),
 * connections (socket) or consumers (a queue consumer). Field names mirror the extension's schema
 * (ext/src/stats/mod.rs).
 */
readonly class Snapshot
{
    public function __construct(
        public string $name,
        public int $pid,
        public int $updatedAtMs,
        public int $startedAtMs,
        public float $uptimeSeconds,
        public Memory $memory,
        public float $cpuPercent,
        public int $runtimeTasks,
        public ?Requests $requests,
        public ?Connections $connections,
        public ?Consumers $consumers = null,
    ) {
    }

    /**
     * Parses a decoded snapshot frame body. Returns null when the payload is not a
     * usable snapshot (missing name or a non-positive pid), so a malformed frame is
     * dropped rather than polluting the store.
     */
    public static function fromDecoded(mixed $data): ?self
    {
        if (!is_array($data)) {
            return null;
        }

        $name = is_string($data['name'] ?? null) ? $data['name'] : '';
        $pid  = is_int($data['pid'] ?? null) || is_numeric($data['pid'] ?? null) ? (int) $data['pid'] : 0;

        if ($name === '' || $pid <= 0) {
            return null;
        }

        $memory = Memory::fromArray(is_array($data['memory'] ?? null) ? $data['memory'] : []);

        return new self(
            name: $name,
            pid: $pid,
            updatedAtMs: is_numeric($data['updatedAtMs'] ?? null) ? (int) $data['updatedAtMs'] : 0,
            startedAtMs: is_numeric($data['startedAtMs'] ?? null) ? (int) $data['startedAtMs'] : 0,
            uptimeSeconds: is_numeric($data['uptimeSeconds'] ?? null) ? (float) $data['uptimeSeconds'] : 0.0,
            memory: $memory,
            cpuPercent: is_numeric($data['cpuPercent'] ?? null) ? (float) $data['cpuPercent'] : 0.0,
            runtimeTasks: is_numeric($data['runtimeTasks'] ?? null) ? (int) $data['runtimeTasks'] : 0,
            requests: is_array($data['requests'] ?? null) ? Requests::fromArray($data['requests']) : null,
            connections: is_array($data['connections'] ?? null) ? Connections::fromArray($data['connections']) : null,
            consumers: is_array($data['consumers'] ?? null) ? Consumers::fromArray($data['consumers']) : null,
        );
    }
}
