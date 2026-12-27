<?php

declare(strict_types=1);

namespace SConcur\Telemetry;

use Closure;
use SensitiveParameter;

/**
 * The telemetry control plane embedded in the worker master: a unix-socket collector
 * (workers push snapshots in) and an HTTP/SSE panel (operators read the pool out),
 * sharing one in-memory Store. It owns no thread — the master drives it by calling
 * poll() once per supervision tick, in place of the old blind usleep. poll() selects
 * over all telemetry sockets with the tick as its timeout, so supervision keeps its
 * cadence and is never blocked on telemetry I/O.
 *
 * Telemetry is optional: if either listener fails to bind, the runtime disables
 * itself (poll() falls back to a plain sleep) and the master runs on unaffected.
 */
class TelemetryRuntime
{
    protected const int SSE_PUSH_INTERVAL_MS = 1_000;

    // The master's own memory and CPU are read on the cadence a worker reads its own
    // (ext/src/stats/metrics.rs, SAMPLE_INTERVAL): the proportional share costs a walk
    // of the page tables, and both describe the process over minutes, not seconds.
    protected const int METRICS_SAMPLE_INTERVAL_MS = 5_000;

    protected Store $store;

    protected Collector $collector;

    protected PanelServer $panel;

    protected MasterMetrics $masterMetrics;

    protected WatchdogCounters $watchdogCounters;

    protected bool $enabled = false;

    protected int $lastSsePushMs = 0;

    protected int $lastMetricsSampleMs = 0;

    /**
     * @param int                        $masterStartedAtMs the master's serve start (epoch ms),
     *                                                      reported as the master's start datetime
     * @param null|Closure(string): void $logError
     */
    public function __construct(
        string $socketPath,
        int $panelPort,
        #[SensitiveParameter]
        string $adminToken,
        string $name,
        int $masterStartedAtMs = 0,
        ?Closure $logError = null,
        string $panelHost = '127.0.0.1',
        float $clientReadTimeoutSeconds = 5.0,
    ) {
        $this->store            = new Store();
        $this->masterMetrics    = new MasterMetrics($masterStartedAtMs);
        $this->watchdogCounters = new WatchdogCounters();
        $this->collector        = new Collector(
            socketPath: $socketPath,
            store: $this->store,
            logError: $logError,
        );
        $this->panel = new PanelServer(
            port: $panelPort,
            token: $adminToken,
            name: $name,
            store: $this->store,
            aggregator: new Aggregator(),
            masterMetrics: $this->masterMetrics,
            watchdogCounters: $this->watchdogCounters,
            logError: $logError,
            host: $panelHost,
            clientReadTimeoutSeconds: $clientReadTimeoutSeconds,
        );
    }

    /**
     * Counts a worker the watchdog killed, for the panel and the Prometheus scrape. Counted
     * here and not from a snapshot: the worker cannot report its own killing.
     */
    public function recordWatchdogKill(string $group): void
    {
        $this->watchdogCounters->increment($group);
    }

    /**
     * Binds both listeners. If either fails the runtime stays disabled (and both are
     * torn down) so the master is never left with a half-open telemetry plane.
     */
    public function start(): void
    {
        $collectorBound = $this->collector->start();
        $panelBound     = $this->panel->start();

        if (!$collectorBound || !$panelBound) {
            $this->collector->stop();
            $this->panel->stop();

            return;
        }

        $this->enabled = true;
    }

    /**
     * Whether both listeners bound. A disabled runtime answers nothing and poll() is a
     * plain sleep, so whoever cares that the plane is actually up — a master reporting
     * it, a test asserting it — reads it here instead of inferring it from a later
     * connection failure.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The port the panel bound, 0 while disabled. It answers the requested port in the
     * ordinary case and the kernel's choice when 0 was requested, which is how a caller
     * that wants any free port learns the one it got.
     */
    public function panelPort(): int
    {
        return $this->panel->port();
    }

    /**
     * Services telemetry I/O for up to $timeoutMicros, then returns so the master can
     * run its supervision pass. When disabled this is just the tick sleep, so the
     * master loop cadence is identical to before.
     */
    public function poll(int $timeoutMicros): void
    {
        if (!$this->enabled) {
            usleep($timeoutMicros);

            return;
        }

        $nowNs      = hrtime(true);
        $deadlineNs = $nowNs + max(0, $timeoutMicros) * 1_000;

        $this->panel->sweepIdleClients($nowNs);
        $this->collector->sweepIdleConnections($nowNs);

        $nowMs = (int) (microtime(true) * 1000);

        if ($nowMs - $this->lastMetricsSampleMs >= self::METRICS_SAMPLE_INTERVAL_MS) {
            $this->masterMetrics->sample($nowMs / 1000);

            $this->lastMetricsSampleMs = $nowMs;
        }

        if ($nowMs - $this->lastSsePushMs >= self::SSE_PUSH_INTERVAL_MS) {
            $this->panel->pushSse($nowMs);

            $this->lastSsePushMs = $nowMs;
        }

        // Spend the full tick budget servicing telemetry sockets so high-rate
        // traffic cannot amplify WorkerMaster::supervise() passes, and sleep out
        // remaining time if stream_select() fails (EINTR / FD_SETSIZE) instead
        // of spinning at 100% CPU.
        for ($iteration = 0; $iteration < 64; $iteration++) {
            $remainingNs = $deadlineNs - hrtime(true);

            if ($remainingNs <= 0 && $iteration > 0) {
                return;
            }

            $remainingMicros = max(0, intdiv($remainingNs, 1_000));
            $read            = $this->collector->readStreams() + $this->panel->readStreams();
            $write           = $this->panel->writeStreams();

            if ($read === [] && $write === []) {
                if ($remainingMicros > 0) {
                    usleep($remainingMicros);
                }

                return;
            }

            $except  = [];
            $seconds = intdiv($remainingMicros, 1_000_000);
            $micros  = $remainingMicros % 1_000_000;
            $ready   = @stream_select($read, $write, $except, $seconds, $micros);

            if ($ready === false) {
                $sleepMicros = min($remainingMicros, 10_000);

                if ($sleepMicros > 0) {
                    usleep($sleepMicros);
                }

                return;
            }

            if ($ready === 0) {
                return;
            }

            foreach ($read as $stream) {
                $streamId = (int) $stream;

                if ($this->collector->owns($streamId)) {
                    $this->collector->onReadable($stream);
                } elseif ($this->panel->owns($streamId)) {
                    $this->panel->onReadable($stream);
                }
            }

            foreach ($write as $stream) {
                if ($this->panel->owns((int) $stream)) {
                    $this->panel->onWritable($stream);
                }
            }
        }
    }

    public function stop(): void
    {
        if (!$this->enabled) {
            return;
        }

        $this->panel->stop();
        $this->collector->stop();

        $this->enabled = false;
    }
}
