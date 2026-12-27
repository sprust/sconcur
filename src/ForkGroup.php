<?php

declare(strict_types=1);

namespace SConcur;

use Closure;
use Fiber;
use Generator;
use SConcur\Exceptions\Fork\ForkGroupStateException;
use SConcur\Fork\ForkTask;
use SConcur\Process\ProcessControl;
use SConcur\Scheduler\Scheduler;

/**
 * CPU parallelism through fork-per-task. The parent must remain single-threaded and
 * runtime-free; each child inherits its closure and may start its own SConcur runtime.
 * Callbacks start when iterate()/waitResults()/waitAll() drives the group.
 */
class ForkGroup
{
    protected int $counter = 0;

    /** @var array<string, array{callback: Closure(): mixed, timeoutMs: int}> */
    protected array $pending = [];

    /** @var array<string, ForkTask> */
    protected array $running = [];

    protected bool $iterating = false;

    protected bool $stopped = false;

    protected function __construct(protected int $maxConcurrency, protected int $maxResultBytes)
    {
        if ($maxConcurrency < 1 || $maxResultBytes < 1024 || $maxResultBytes > 1_073_741_824) {
            throw new ForkGroupStateException('Require maxConcurrency >= 1 and 1024 <= maxResultBytes <= 1 GiB');
        }

        if (Fiber::getCurrent() !== null || Scheduler::hasLiveCoroutines()) {
            throw new ForkGroupStateException('ForkGroup requires the main script without live SConcur coroutines');
        }

        ProcessControl::assertForkable();
    }

    public static function create(int $maxConcurrency = 2, int $maxResultBytes = 16_777_216): self
    {
        return new self(
            maxConcurrency: $maxConcurrency,
            maxResultBytes: $maxResultBytes,
        );
    }

    /** @param Closure(): mixed $callback */
    public function add(Closure $callback, int $timeoutMs = 0): string
    {
        if ($this->stopped || $timeoutMs < 0) {
            throw new ForkGroupStateException('Cannot add to a stopped group or use a negative timeoutMs');
        }

        $key                 = 'fork-' . ++$this->counter;
        $this->pending[$key] = [
            'callback'  => $callback,
            'timeoutMs' => $timeoutMs,
        ];

        return $key;
    }

    /** @return Generator<string, mixed> */
    public function iterate(): Generator
    {
        if ($this->iterating || $this->stopped || Fiber::getCurrent() !== null) {
            throw new ForkGroupStateException('ForkGroup requires one active iterator outside a Fiber');
        }

        $this->iterating = true;

        try {
            while ($this->pending !== [] || $this->running !== []) {
                while ($this->pending !== [] && count($this->running) < $this->maxConcurrency) {
                    $key    = array_key_first($this->pending);
                    $queued = $this->pending[$key];

                    $this->running[$key] = ForkTask::launch(
                        taskKey: (string) $key,
                        callback: $queued['callback'],
                        timeoutMs: $queued['timeoutMs'],
                        maxResultBytes: $this->maxResultBytes,
                    );

                    unset($this->pending[$key]);
                }

                $progress = false;

                foreach ($this->running as $key => $forkTask) {
                    if (!$forkTask->poll()) {
                        continue;
                    }

                    $result = $forkTask->result();

                    $forkTask->stop();

                    unset($this->running[$key]);

                    $progress = true;

                    yield (string) $key => $result;

                    if ($this->isStopped()) {
                        return;
                    }
                }

                if (!$progress) {
                    usleep(1000);
                }
            }
        } finally {
            $this->stop();
            $this->iterating = false;
        }
    }

    /** @return array<string, mixed> */
    public function waitResults(): array
    {
        return iterator_to_array($this->iterate());
    }

    public function waitAll(): int
    {
        return iterator_count($this->iterate());
    }

    public function isStopped(): bool
    {
        return $this->stopped;
    }

    /** Stops queued and running tasks. SIGKILL does not run the child's finally blocks. */
    public function stop(): void
    {
        $this->stopped = true;
        $this->pending = [];

        try {
            foreach ($this->running as $forkTask) {
                $forkTask->stop();
            }
        } finally {
            $this->running = [];
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
