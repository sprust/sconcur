<?php

declare(strict_types=1);

namespace SConcur\ThreadProbe\Fixture;

use RuntimeException;
use function SConcur\ThreadProbe\probe_run;
use function SConcur\ThreadProbe\probe_thread_id;
use function SConcur\ThreadProbe\probe_counts;

class ProbeFailure extends RuntimeException
{
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new ProbeFailure(
            message: $message,
        );
    }
}

function input(string $mode, int $iterations, string $payload): string
{
    return $mode . "\0" . $iterations . "\0" . $payload;
}

/** @return array{header: array<string, mixed>, payload: string} */
function decode(string $value): array
{
    [
        $header,
        $payload,
    ] = explode("\n", $value, 2);

    return [
        'header'  => json_decode($header, true, flags: JSON_THROW_ON_ERROR),
        'payload' => $payload,
    ];
}

/** @return array{wall_ns: int, jobs: list<array<string, mixed>>} */
function forkBatch(string $workerFile, string $input): array
{
    $children  = [];
    $startedNs = hrtime(true);

    for ($index = 0; $index < 2; $index++) {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        check(
            condition: $sockets !== false,
            message: 'cannot create a baseline socket pair',
        );
        $processId = pcntl_fork();
        check(
            condition: $processId >= 0,
            message: 'cannot fork a baseline worker',
        );

        if ($processId === 0) {
            fclose($sockets[0]);

            foreach ($children as $child) {
                fclose($child['socket']);
            }

            $GLOBALS['probe_input'] = $input;
            $value                  = require $workerFile;
            $offset                 = 0;

            while ($offset < strlen($value)) {
                $written = fwrite($sockets[1], substr($value, $offset));

                if ($written === false || $written === 0) {
                    exit(2);
                }

                $offset += $written;
            }

            fclose($sockets[1]);
            exit(0);
        }

        fclose($sockets[1]);
        $children[] = [
            'pid'    => $processId,
            'socket' => $sockets[0],
        ];
    }

    $jobs = [];

    foreach ($children as $child) {
        $value = stream_get_contents($child['socket']);
        fclose($child['socket']);
        pcntl_waitpid($child['pid'], $status);
        check(
            condition: pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0,
            message: 'baseline worker failed',
        );
        check(
            condition: is_string($value) && $value !== '',
            message: 'baseline worker returned no data',
        );
        $decoded = decode($value);
        $jobs[]  = [
            'ok'        => true,
            'value'     => $value,
            'cpu_ns'    => $decoded['header']['process_cpu_ns'],
            'thread_id' => $decoded['header']['thread_id'],
        ];
    }

    return [
        'wall_ns' => hrtime(true) - $startedNs,
        'jobs'    => $jobs,
    ];
}

/** @return array{wall_ns: int, jobs: list<array<string, mixed>>} */
function threadBatch(string $workerFile, string $input, bool $parallel): array
{
    $startedNs = hrtime(true);
    $jobs      = probe_run(
        filename: $workerFile,
        inputs: [
            $input,
            $input,
        ],
        parallel: $parallel,
    );

    return [
        'wall_ns' => hrtime(true) - $startedNs,
        'jobs'    => $jobs,
    ];
}

/** @param array{wall_ns: int, jobs: list<array<string, mixed>>} $batch */
function validateBatch(array $batch, string $payload, bool $sameProcess): void
{
    check(
        condition: count($batch['jobs']) === 2,
        message: 'the batch must contain two jobs',
    );
    $threadIds = [];
    $sums      = [];

    foreach ($batch['jobs'] as $job) {
        check(
            condition: $job['ok'],
            message: 'a PHP worker failed',
        );
        $decoded = decode($job['value']);
        $header  = $decoded['header'];

        check(
            condition: $decoded['payload'] === $payload,
            message: 'the returned binary payload changed',
        );
        check(
            condition: $header['input_sha256'] === hash('sha256', $payload),
            message: 'the input binary payload changed',
        );
        check(
            condition: $header['worker_state'] === 1,
            message: 'a worker inherited another worker\'s PHP static state',
        );
        check(
            condition: ($header['pid'] === getmypid()) === $sameProcess,
            message: 'unexpected process ownership',
        );
        check(
            condition: $header['thread_id'] !== probe_thread_id(),
            message: 'a worker ran on the caller thread',
        );

        foreach ($header['suspended_on'] as $threadId) {
            check(
                condition: $threadId === $header['thread_id'],
                message: 'Fiber::start changed its thread',
            );
        }

        foreach ($header['fibers'] as $fiber) {
            check(
                condition: $fiber['before_thread_id'] === $header['thread_id'],
                message: 'a Fiber started on a foreign thread',
            );
            check(
                condition: $fiber['after_thread_id'] === $header['thread_id'],
                message: 'Fiber::resume changed its thread',
            );
            check(
                condition: $fiber['resume_token'] === 42,
                message: 'the resumed Fiber lost its value',
            );
            $sums[] = $fiber['sum'];
        }

        $threadIds[] = $header['thread_id'];
    }

    check(
        condition: count(array_unique($threadIds)) === 2,
        message: 'workers must have distinct OS thread ids',
    );
    check(
        condition: count(array_unique($sums)) === 1,
        message: 'the CPU calculation differs between workers',
    );
}

/** @return array{rss_kib: int, pss_kib: int, descriptors: int} */
function resources(): array
{
    $rollup = file_get_contents('/proc/self/smaps_rollup');
    preg_match('/^Rss:\s+(\d+)/m', $rollup, $rss);
    preg_match('/^Pss:\s+(\d+)/m', $rollup, $pss);

    return [
        'rss_kib'     => (int) $rss[1],
        'pss_kib'     => (int) $pss[1],
        'descriptors' => count(glob('/proc/self/fd/*')),
    ];
}

check(
    condition: PHP_ZTS && PHP_VERSION_ID === 80415,
    message: 'this experiment requires PHP 8.4.15 ZTS',
);
check(
    condition: !extension_loaded('sconcur'),
    message: 'the process-wide production core must not be loaded',
);

$workerFile = __DIR__ . '/worker.php';
$payload    = str_repeat("\0\xffinput\xfe", 128);
$cpuInput   = input(
    mode: 'cpu',
    iterations: 20_000_000,
    payload: $payload,
);
$measurements = [];

// Complete every fork before starting any native PHP worker threads.
foreach (range(1, 3) as $round) {
    $batch = forkBatch(
        workerFile: $workerFile,
        input: $cpuInput,
    );
    validateBatch(
        batch: $batch,
        payload: $payload,
        sameProcess: false,
    );
    $measurements['fork'][] = $batch;
}

foreach ([
    'sequential',
    'parallel',
] as $mode) {
    foreach (range(1, 3) as $round) {
        $batch = threadBatch(
            workerFile: $workerFile,
            input: $cpuInput,
            parallel: $mode === 'parallel',
        );
        validateBatch(
            batch: $batch,
            payload: $payload,
            sameProcess: true,
        );
        $measurements[$mode][] = $batch;
    }
}

$summary = [];

foreach ($measurements as $mode => $batches) {
    $wallMs   = array_map(static fn(array $batch): float => $batch['wall_ns'] / 1_000_000, $batches);
    $cpuRatio = array_map(
        static fn(array $batch): float => array_sum(array_column($batch['jobs'], 'cpu_ns')) / $batch['wall_ns'],
        $batches,
    );
    sort($wallMs);
    sort($cpuRatio);
    $summary[$mode] = [
        'median_wall_ms'   => $wallMs[1],
        'median_cpu_ratio' => $cpuRatio[1],
    ];
}

$summary['speedup']       = $summary['sequential']['median_wall_ms'] / $summary['parallel']['median_wall_ms'];
$summary['parallel_gate'] = $summary['parallel']['median_cpu_ratio'] > 1.2 && $summary['speedup'] > 1.2;

$transfers = [];

foreach ([
    0,
    1024,
    65536,
    1048576,
] as $sizeBytes) {
    $binary    = substr(str_repeat(implode('', array_map('chr', range(0, 255))), intdiv($sizeBytes, 256) + 1), 0, $sizeBytes);
    $startedNs = hrtime(true);
    $jobs      = probe_run(
        filename: $workerFile,
        inputs: [
            input(
                mode: 'echo',
                iterations: 0,
                payload: $binary,
            ),
            input(
                mode: 'echo',
                iterations: 0,
                payload: $binary,
            ),
        ],
    );

    foreach ($jobs as $job) {
        check(
            condition: $job['ok'] && $job['value'] === $binary,
            message: 'a binary string did not survive a round trip',
        );
    }

    $transfers[] = [
        'payload_bytes' => $sizeBytes,
        'batch_ms'      => (hrtime(true) - $startedNs) / 1_000_000,
    ];
}

$startedNs = hrtime(true);
$timerJobs = probe_run(
    filename: $workerFile,
    inputs: [
        input(
            mode: 'timers',
            iterations: 0,
            payload: 'left',
        ),
        input(
            mode: 'timers',
            iterations: 0,
            payload: 'right',
        ),
    ],
);
$timerWallMs   = (hrtime(true) - $startedNs) / 1_000_000;
$timerContexts = [];

foreach ($timerJobs as $index => $job) {
    check(
        condition: $job['ok'] && $job['context_id'] > 0,
        message: 'a timer worker failed',
    );
    $timerContexts[] = $job['context_id'];
    $decoded         = decode($job['value']);
    check(
        condition: $decoded['payload'] === ($index === 0 ? 'left' : 'right'),
        message: 'timer routing changed its owner',
    );
    $taskIds = [];

    foreach ($decoded['header']['fibers'] as $fiber) {
        check(
            condition: $fiber['timer_started'],
            message: 'the native timer was not scheduled',
        );
        check(
            condition: $fiber['before_thread_id'] === $job['thread_id'],
            message: 'a timer Fiber started on a foreign thread',
        );
        check(
            condition: $fiber['after_thread_id'] === $job['thread_id'],
            message: 'a native result resumed a foreign PHP thread',
        );
        check(
            condition: $fiber['resume_token'] === 42,
            message: 'a native timer lost its resume value',
        );
        $taskIds[] = $fiber['task_id'];
    }

    sort($taskIds);
    check(
        condition: $taskIds === [
            1,
            2,
            3,
            4,
        ],
        message: 'a local task id was lost or delivered twice',
    );
}

check(
    condition: count(array_unique($timerContexts)) === 2,
    message: 'independent workers shared a native context id',
);

foreach ([
    'throw',
    'exit',
    'pending-exit',
] as $mode) {
    $siblingMode = $mode === 'pending-exit' ? 'timers' : 'echo';
    $jobs        = probe_run(
        filename: $workerFile,
        inputs: [
            input(
                mode: $mode,
                iterations: 0,
                payload: '',
            ),
            input(
                mode: $siblingMode,
                iterations: 0,
                payload: 'sibling',
            ),
        ],
    );
    check(
        condition: !$jobs[0]['ok'],
        message: 'a failing worker must be reported as failed',
    );
    $siblingValue = $siblingMode === 'timers' ? decode($jobs[1]['value'])['payload'] : $jobs[1]['value'];
    check(
        condition: $jobs[1]['ok'] && $siblingValue === 'sibling',
        message: 'a worker failure affected its sibling',
    );

    if ($mode === 'exit' || $mode === 'pending-exit') {
        check(
            condition: $jobs[0]['exit_status'] === 17,
            message: 'the worker exit status was lost',
        );
    }
}

foreach (range(1, 200) as $attempt) {
    if (probe_counts()['timers'] === 0) {
        break;
    }

    usleep(1000);
}

check(
    condition: probe_counts() === [
        'contexts' => 0,
        'timers'   => 0,
    ],
    message: 'worker teardown left native contexts or timers',
);

foreach (range(1, 10) as $index) {
    probe_run(
        filename: $workerFile,
        inputs: [input(
            mode: 'echo',
            iterations: 0,
            payload: 'warm',
        )],
    );
}

$soakRounds      = max(1, min(10000, (int) (getenv('PROBE_SOAK_ROUNDS') ?: 1000)));
$before          = resources();
$resourceSamples = [];

foreach (range(1, $soakRounds) as $index) {
    $jobs = probe_run(
        filename: $workerFile,
        inputs: [
            input(
                mode: 'echo',
                iterations: 0,
                payload: 'a',
            ),
            input(
                mode: 'echo',
                iterations: 0,
                payload: 'b',
            ),
        ],
    );
    check(
        condition: $jobs[0]['ok'] && $jobs[1]['ok'],
        message: 'a repeated request failed',
    );

    if ($index % max(1, intdiv($soakRounds, 10)) === 0) {
        $resourceSamples[] = resources();
    }
}

$after = resources();
check(
    condition: $after['descriptors'] === $before['descriptors'],
    message: 'request teardown leaked descriptors',
);

check(
    condition: probe_counts() === [
        'contexts' => 0,
        'timers'   => 0,
    ],
    message: 'the lifecycle run left native state behind',
);

$report = [
    'created_at_utc'            => gmdate('c'),
    'loaded_extensions'         => get_loaded_extensions(),
    'cpu_iterations_per_worker' => 20_000_000,
    'php_version'               => PHP_VERSION,
    'zts'                       => PHP_ZTS,
    'main_pid'                  => getmypid(),
    'main_thread_id'            => probe_thread_id(),
    'summary'                   => $summary,
    'transfers'                 => $transfers,
    'native_timers'             => [
        'batch_ms'     => $timerWallMs,
        'context_ids'  => $timerContexts,
        'local_tasks'  => [
            1,
            2,
            3,
            4,
        ],
    ],
    'soak_rounds'     => $soakRounds,
    'resources'       => [
        'before'  => $before,
        'samples' => $resourceSamples,
        'after'   => $after,
    ],
    'measurements'    => $measurements,
];

// Payload contents are checked above; keep the saved report small.
foreach ($report['measurements'] as &$batches) {
    foreach ($batches as &$batch) {
        foreach ($batch['jobs'] as &$job) {
            $job['value'] = decode($job['value'])['header'];
        }
    }
}
unset($batches, $batch, $job);

$json         = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
$writtenBytes = file_put_contents('/results/run-' . gmdate('Ymd-His') . '.json', $json);
check(
    condition: $writtenBytes === strlen($json),
    message: 'the experiment report could not be saved',
);
echo $json;

check(
    condition: $summary['parallel_gate'],
    message: 'CPU parallelism gate failed; inspect CPU allocation and saved measurements',
);
