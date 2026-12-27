<?php

declare(strict_types=1);

namespace SConcur\ThreadProbe\Fixture;

use Fiber;
use function SConcur\ThreadProbe\probe_input;
use function SConcur\ThreadProbe\probe_thread_id;
use function SConcur\ThreadProbe\probe_timer;
use function SConcur\ThreadProbe\probe_wait;
use function SConcur\ThreadProbe\probe_context_id;

class WorkerState
{
    protected static int $counter = 0;

    public static function increment(): int
    {
        return ++self::$counter;
    }
}

// Fork children supply an inherited string; native threads copy their owned
// input into a fresh local Zend string through the probe function.
$input = $GLOBALS['probe_input'] ?? probe_input();
[
    $mode,
    $iterations,
    $payload,
] = explode("\0", $input, 3);

if ($mode === 'echo') {
    return $payload;
}

if ($mode === 'exit') {
    exit(17);
}

if ($mode === 'pending-exit') {
    probe_timer(
        task: 99,
        delayUs: 1_000_000,
    );
    exit(17);
}

if ($mode === 'throw') {
    intdiv(1, 0);
}

$threadId       = probe_thread_id();
$fibers         = [];
$suspendedOn    = [];
$iterations     = (int) $iterations;
$iterationsEach = intdiv($iterations, 4);

for ($index = 0; $index < 4; $index++) {
    $fiber = new Fiber(static function () use ($iterationsEach, $index, $mode, $payload): array {
        $beforeThreadId = probe_thread_id();
        $taskId         = $index + 1;
        $sum            = 0;
        $midpoint       = intdiv($iterationsEach, 2);

        for ($iteration = 0; $iteration < $midpoint; $iteration++) {
            $sum = ($sum + ($iteration ^ 12345)) % 1000000007;
        }

        $timerStarted = $mode !== 'timers' || probe_timer(
            task: $taskId,
            delayUs: ($payload === 'left' ? $taskId : 5 - $taskId) * 5000,
        );
        $token = Fiber::suspend($beforeThreadId);

        for (; $iteration < $iterationsEach; $iteration++) {
            $sum = ($sum + ($iteration ^ 12345)) % 1000000007;
        }

        return [
            'before_thread_id' => $beforeThreadId,
            'after_thread_id'  => probe_thread_id(),
            'resume_token'     => $token,
            'sum'              => $sum,
            'task_id'          => $taskId,
            'timer_started'    => $timerStarted,
        ];
    });

    $suspendedOn[] = $fiber->start();
    $fibers[]      = $fiber;
}

$results = [];

if ($mode === 'timers') {
    $pending = $fibers;

    while ($pending !== []) {
        $completion = probe_wait();
        $taskId     = $completion['task_id'];

        if ($completion['context_id'] !== probe_context_id() || !isset($pending[$taskId - 1])) {
            intdiv(1, 0);
        }

        $fiber = $pending[$taskId - 1];
        $fiber->resume(42);
        $results[] = $fiber->getReturn();
        unset($pending[$taskId - 1]);
    }
} else {
    foreach ($fibers as $fiber) {
        $fiber->resume(42);
        $results[] = $fiber->getReturn();
    }
}

$usage     = getrusage();
$cpuTimeNs = (($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000_000)
    + (($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) * 1000);

$header = [
    'pid'                          => getmypid(),
    'thread_id'                    => $threadId,
    'context_id'                   => probe_context_id(),
    'iterations_per_fiber'         => $iterationsEach,
    'worker_state'                 => WorkerState::increment(),
    'suspended_on'                 => $suspendedOn,
    'fibers'                       => $results,
    'input_sha256'                 => hash('sha256', $payload),
    'process_cpu_ns'               => $cpuTimeNs,
    'process_peak_rss_kib'         => $usage['ru_maxrss'],
];

return json_encode($header, JSON_THROW_ON_ERROR) . "\n" . $payload;
