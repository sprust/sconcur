<?php

declare(strict_types=1);

namespace SConcur\Telemetry\Render;

use SConcur\Telemetry\Dto\Aggregate;
use SConcur\Telemetry\Dto\GroupAggregate;
use SConcur\Telemetry\Dto\Connections;
use SConcur\Telemetry\Dto\Requests;
use SConcur\Telemetry\Dto\WorkerEntry;

/**
 * Renders the aggregate in the Prometheus text exposition format — the default
 * representation, schema-identical to the renderer this replaced when it moved out of
 * the extension: pool totals (sconcur_pool_*) plus per-worker series (sconcur_worker_*,
 * labelled with pid).
 */
class PrometheusRenderer
{
    public function contentType(): string
    {
        return 'text/plain; version=0.0.4; charset=utf-8';
    }

    public function render(Aggregate $aggregate): string
    {
        $name       = $this->escapeLabel($aggregate->name);
        $poolLabels = '{name="' . $name . '"}';
        $totals     = $aggregate->totals;

        $output = '';

        $output .= $this->family('sconcur_pool_workers', 'Live workers in the pool.', 'gauge', $poolLabels, (string) $aggregate->workersTotal);
        $output .= $this->family('sconcur_pool_workers_hung', 'Workers flagged hung (alive but stale snapshot).', 'gauge', $poolLabels, (string) $aggregate->workersHung);
        $output .= $this->family('sconcur_pool_watchdog_kills_total', 'Workers the watchdog killed for not answering, since the master started.', 'counter', $poolLabels, (string) $aggregate->watchdogKills);
        $output .= $this->family('sconcur_pool_memory_rss_bytes', 'Pool resident set size (with the extension).', 'gauge', $poolLabels, (string) $totals->memory->rssBytes);
        $output .= $this->family('sconcur_pool_memory_pss_bytes', 'Pool proportional set size: shared pages divided among the processes mapping them.', 'gauge', $poolLabels, (string) $totals->memory->pssBytes);
        $output .= $this->family('sconcur_pool_memory_swap_pss_bytes', 'Pool proportional share of swap.', 'gauge', $poolLabels, (string) $totals->memory->swapPssBytes);
        $output .= $this->family('sconcur_pool_cpu_percent', 'Pool CPU usage (sum of per-process percentages).', 'gauge', $poolLabels, $this->float($totals->cpuPercent));
        $output .= $this->family('sconcur_pool_runtime_tasks', 'Live tasks in the extension runtime, summed over the pool.', 'gauge', $poolLabels, (string) $totals->runtimeTasks);

        $master = $aggregate->master;

        if ($master !== null) {
            $output .= $this->family('sconcur_master_start_time_seconds', 'Master process start (unix seconds).', 'gauge', $poolLabels, (string) intdiv($master->startedAtMs, 1000));
            $output .= $this->family('sconcur_master_uptime_seconds', 'Master process uptime, in seconds.', 'gauge', $poolLabels, $this->float($master->uptimeSeconds));
            $output .= $this->family('sconcur_master_memory_rss_bytes', 'Master process resident set size.', 'gauge', $poolLabels, (string) $master->memory->rssBytes);
            $output .= $this->family('sconcur_master_memory_pss_bytes', 'Master process proportional set size.', 'gauge', $poolLabels, (string) $master->memory->pssBytes);
            $output .= $this->family('sconcur_master_memory_swap_pss_bytes', 'Master process proportional share of swap.', 'gauge', $poolLabels, (string) $master->memory->swapPssBytes);
            $output .= $this->family('sconcur_master_cpu_percent', 'Master process CPU usage percent.', 'gauge', $poolLabels, $this->float($master->cpuPercent));
        }

        if ($totals->requests !== null) {
            $requests = $totals->requests;

            $output .= $this->family('sconcur_pool_requests_completed_total', 'Requests completed across the pool.', 'counter', $poolLabels, (string) $requests->completed);
            $output .= $this->family('sconcur_pool_requests_avg_ms', 'Average request duration across the pool (weighted by completed).', 'gauge', $poolLabels, $this->float($requests->avgMs));
            $output .= $this->family('sconcur_pool_requests_in_flight', 'Requests in flight across the pool.', 'gauge', $poolLabels, (string) $requests->inFlight);
            $output .= $this->family('sconcur_pool_requests_in_flight_1to5s', 'In-flight requests aged [1s, 5s).', 'gauge', $poolLabels, (string) $requests->inFlight1to5s);
            $output .= $this->family('sconcur_pool_requests_in_flight_5to15s', 'In-flight requests aged [5s, 15s).', 'gauge', $poolLabels, (string) $requests->inFlight5to15s);
            $output .= $this->family('sconcur_pool_requests_in_flight_over15s', 'In-flight requests aged >= 15s.', 'gauge', $poolLabels, (string) $requests->inFlightOver15s);
        }

        if ($totals->consumers !== null) {
            $consumers = $totals->consumers;

            $output .= $this->family('sconcur_pool_consumer_coroutines', 'Consumers open across the pool, one per coroutine.', 'gauge', $poolLabels, (string) $consumers->coroutines);
            $output .= $this->family('sconcur_pool_deliveries_total', 'Deliveries handed to the workers across the pool.', 'counter', $poolLabels, (string) $consumers->delivered);
            $output .= $this->family('sconcur_pool_deliveries_acked_total', 'Deliveries acknowledged across the pool.', 'counter', $poolLabels, (string) $consumers->acked);
            $output .= $this->family('sconcur_pool_deliveries_refused_total', 'Deliveries nacked or rejected across the pool.', 'counter', $poolLabels, (string) $consumers->refused);
            $output .= $this->family('sconcur_pool_deliveries_timed_total', 'Deliveries whose time in a handler was measured.', 'counter', $poolLabels, (string) $consumers->timed);
            $output .= $this->family('sconcur_pool_deliveries_avg_ms', 'Average time a delivery spends in a handler (weighted by the deliveries timed).', 'gauge', $poolLabels, $this->float($consumers->avgMs));
            $output .= $this->family('sconcur_pool_deliveries_in_flight', 'Deliveries in flight across the pool.', 'gauge', $poolLabels, (string) $consumers->inFlight);
            $output .= $this->family('sconcur_pool_deliveries_in_flight_1to5s', 'In-flight deliveries aged [1s, 5s).', 'gauge', $poolLabels, (string) $consumers->inFlight1to5s);
            $output .= $this->family('sconcur_pool_deliveries_in_flight_5to15s', 'In-flight deliveries aged [5s, 15s).', 'gauge', $poolLabels, (string) $consumers->inFlight5to15s);
            $output .= $this->family('sconcur_pool_deliveries_in_flight_over15s', 'In-flight deliveries aged >= 15s.', 'gauge', $poolLabels, (string) $consumers->inFlightOver15s);
        }

        if ($totals->connections !== null) {
            $connections = $totals->connections;

            $output .= $this->family('sconcur_pool_connections_active', 'Open connections across the pool.', 'gauge', $poolLabels, (string) $connections->active);
            $output .= $this->family('sconcur_pool_connections_accepted_total', 'Connections accepted across the pool.', 'counter', $poolLabels, (string) $connections->totalAccepted);
        }

        $output .= $this->workerMetrics($aggregate, $name);

        return $output;
    }

    protected function workerMetrics(Aggregate $aggregate, string $name): string
    {
        $output = '';

        /** @var array<int, array{0: string, 1: string, 2: callable(WorkerEntry): string}> $processMetrics */
        $processMetrics = [
            ['sconcur_worker_hung', 'Whether the worker is flagged hung (1) or not (0).', fn(WorkerEntry $worker): string => $worker->hung ? '1' : '0'],
            ['sconcur_worker_snapshot_age_ms', "Age of the worker's last snapshot, in milliseconds.", fn(WorkerEntry $worker): string => (string) $worker->snapshotAgeMs],
            ['sconcur_worker_start_time_seconds', 'Worker serve-loop start (unix seconds).', fn(WorkerEntry $worker): string => (string) intdiv($worker->startedAtMs, 1000)],
            ['sconcur_worker_uptime_seconds', 'Worker serve-loop uptime, in seconds.', fn(WorkerEntry $worker): string => $this->float($worker->uptimeSeconds)],
            ['sconcur_worker_cpu_percent', 'Worker CPU usage percent.', fn(WorkerEntry $worker): string => $this->float($worker->cpuPercent)],
            ['sconcur_worker_runtime_tasks', 'Live tasks in the extension runtime.', fn(WorkerEntry $worker): string => (string) $worker->runtimeTasks],
            ['sconcur_worker_memory_rss_bytes', 'Worker resident set size (with the extension).', fn(WorkerEntry $worker): string => (string) $worker->memory->rssBytes],
            ['sconcur_worker_memory_pss_bytes', 'Worker proportional set size.', fn(WorkerEntry $worker): string => (string) $worker->memory->pssBytes],
            ['sconcur_worker_memory_swap_pss_bytes', 'Worker proportional share of swap.', fn(WorkerEntry $worker): string => (string) $worker->memory->swapPssBytes],
        ];

        foreach ($processMetrics as [$metricName, $help, $value]) {
            $output .= $this->header($metricName, $help, 'gauge');

            foreach ($aggregate->workers as $worker) {
                $output .= $metricName . $this->workerLabels($name, $worker->pid, $worker->group) . ' ' . $value($worker) . "\n";
            }
        }

        $output .= $this->groupMetrics($aggregate, $name);

        if ($aggregate->totals->requests !== null) {
            $output .= $this->workerRequests($aggregate, $name);
        }

        if ($aggregate->totals->connections !== null) {
            $output .= $this->workerConnections($aggregate, $name);
        }

        return $output;
    }

    /**
     * The same process metrics per pool. A master runs unlike pools, and a single
     * sconcur_pool_* series sums what cannot be summed — these carry a group label so a
     * dashboard can split them.
     */
    protected function groupMetrics(Aggregate $aggregate, string $name): string
    {
        if ($aggregate->groups === []) {
            return '';
        }

        /** @var array<int, array{0: string, 1: string, 2: string, 3: callable(GroupAggregate): string}> $metrics */
        $metrics = [
            ['sconcur_group_workers', 'Live workers in the group.', 'gauge', fn(GroupAggregate $group): string => (string) $group->workersTotal],
            ['sconcur_group_workers_hung', 'Workers of the group flagged hung.', 'gauge', fn(GroupAggregate $group): string => (string) $group->workersHung],
            ['sconcur_group_watchdog_kills_total', 'Workers of the group the watchdog killed, since the master started.', 'counter', fn(GroupAggregate $group): string => (string) $group->watchdogKills],
            ['sconcur_group_cpu_percent', 'CPU usage summed over the group.', 'gauge', fn(GroupAggregate $group): string => $this->float($group->totals->cpuPercent)],
            ['sconcur_group_memory_rss_bytes', 'Resident set size summed over the group.', 'gauge', fn(GroupAggregate $group): string => (string) $group->totals->memory->rssBytes],
            ['sconcur_group_memory_pss_bytes', 'Proportional set size summed over the group.', 'gauge', fn(GroupAggregate $group): string => (string) $group->totals->memory->pssBytes],
            ['sconcur_group_memory_swap_pss_bytes', 'Proportional share of swap summed over the group.', 'gauge', fn(GroupAggregate $group): string => (string) $group->totals->memory->swapPssBytes],
            ['sconcur_group_runtime_tasks', 'Live tasks in the extension runtime, summed over the group.', 'gauge', fn(GroupAggregate $group): string => (string) $group->totals->runtimeTasks],
        ];

        $output = '';

        foreach ($metrics as [$metricName, $help, $type, $value]) {
            $output .= $this->header($metricName, $help, $type);

            foreach ($aggregate->groups as $group) {
                $labels = '{name="' . $name . '",group="' . $this->escapeLabel($group->name) . '"}';

                $output .= $metricName . $labels . ' ' . $value($group) . "\n";
            }
        }

        return $output;
    }

    protected function workerRequests(Aggregate $aggregate, string $name): string
    {
        $output = '';

        /** @var array<int, array{0: string, 1: string, 2: string, 3: callable(Requests): string}> $metrics */
        $metrics = [
            ['sconcur_worker_requests_completed_total', 'Requests completed by the worker.', 'counter', fn(Requests $requests): string => (string) $requests->completed],
            ['sconcur_worker_requests_avg_ms', 'Average request duration for the worker.', 'gauge', fn(Requests $requests): string => $this->float($requests->avgMs)],
            ['sconcur_worker_requests_in_flight', 'Requests in flight on the worker.', 'gauge', fn(Requests $requests): string => (string) $requests->inFlight],
        ];

        foreach ($metrics as [$metricName, $help, $type, $value]) {
            $output .= $this->header($metricName, $help, $type);

            foreach ($aggregate->workers as $worker) {
                if ($worker->requests === null) {
                    continue;
                }

                $output .= $metricName . $this->workerLabels($name, $worker->pid) . ' ' . $value($worker->requests) . "\n";
            }
        }

        return $output;
    }

    protected function workerConnections(Aggregate $aggregate, string $name): string
    {
        $output = '';

        /** @var array<int, array{0: string, 1: string, 2: string, 3: callable(Connections): string}> $metrics */
        $metrics = [
            ['sconcur_worker_connections_active', 'Open connections on the worker.', 'gauge', fn(Connections $connections): string => (string) $connections->active],
            ['sconcur_worker_connections_accepted_total', 'Connections accepted by the worker.', 'counter', fn(Connections $connections): string => (string) $connections->totalAccepted],
        ];

        foreach ($metrics as [$metricName, $help, $type, $value]) {
            $output .= $this->header($metricName, $help, $type);

            foreach ($aggregate->workers as $worker) {
                if ($worker->connections === null) {
                    continue;
                }

                $output .= $metricName . $this->workerLabels($name, $worker->pid) . ' ' . $value($worker->connections) . "\n";
            }
        }

        return $output;
    }

    protected function family(string $name, string $help, string $type, string $labels, string $value): string
    {
        return $this->header($name, $help, $type) . $name . $labels . ' ' . $value . "\n";
    }

    protected function header(string $name, string $help, string $type): string
    {
        return '# HELP ' . $name . ' ' . $help . "\n" . '# TYPE ' . $name . ' ' . $type . "\n";
    }

    protected function workerLabels(string $name, int $pid, string $group = ''): string
    {
        $groupLabel = $group === '' ? '' : ',group="' . $this->escapeLabel($group) . '"';

        return '{name="' . $name . '",pid="' . $pid . '"' . $groupLabel . '}';
    }

    protected function escapeLabel(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }

    protected function float(float $value): string
    {
        $formatted = rtrim(rtrim(sprintf('%.4f', $value), '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }
}
