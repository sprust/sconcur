<?php

declare(strict_types=1);

use SConcur\ForkGroup;
use SConcur\Exceptions\Fork\ForkGroupStateException;
use SConcur\Process\ProcessControl;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$iterations = (int) ($argv[1] ?? 10_000_000);
$tasks      = 8;
$rounds     = 3;

if ($iterations < 1) {
    fwrite(STDERR, "Iterations must be positive\n");

    exit(1);
}

$callback = static function () use ($iterations): int {
    $sum = 0;

    for ($index = 0; $index < $iterations; ++$index) {
        $sum += $index % 97;
    }

    return $sum;
};

$beforeDescriptors = count(ProcessControl::openDescriptors());
$measurements      = [];
$expected          = $callback();

foreach ([
    'sequential',
    'fork-1',
    'fork-2',
] as $mode) {
    $elapsedMs = [];

    for ($round = 0; $round < $rounds; ++$round) {
        $startedAtNs = hrtime(true);
        $results     = [];

        if ($mode === 'sequential') {
            for ($task = 0; $task < $tasks; ++$task) {
                $results[] = $callback();
            }
        } else {
            $forkGroup = ForkGroup::create(
                maxConcurrency: $mode === 'fork-1' ? 1 : 2,
            );

            for ($task = 0; $task < $tasks; ++$task) {
                $forkGroup->add(
                    callback: $callback,
                );
            }

            $results = array_values($forkGroup->waitResults());
        }

        $elapsedMs[] = (hrtime(true) - $startedAtNs) / 1_000_000;

        if (count($results) !== $tasks || array_unique($results) !== [$expected]) {
            throw new ForkGroupStateException('The benchmark produced incorrect results');
        }
    }

    sort($elapsedMs);

    $measurements[$mode] = [
        'medianMs'  => $elapsedMs[1],
        'samplesMs' => $elapsedMs,
    ];
}

$children = trim((string) file_get_contents('/proc/self/task/' . getmypid() . '/children'));

if ($children !== '' || count(ProcessControl::openDescriptors()) !== $beforeDescriptors) {
    throw new ForkGroupStateException('The benchmark left children or descriptors behind');
}

echo json_encode([
    'php'                 => PHP_VERSION,
    'zts'                 => PHP_ZTS,
    'iterationsPerTask'   => $iterations,
    'tasksPerRound'       => $tasks,
    'rounds'              => $rounds,
    'measurements'        => $measurements,
    'fork2Speedup'        => $measurements['sequential']['medianMs'] / $measurements['fork-2']['medianMs'],
    'descriptorsRestored' => true,
    'childrenRemaining'   => $children,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
