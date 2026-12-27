<?php

declare(strict_types=1);

namespace SConcur\Fork;

use Closure;
use SConcur\Connection\Extension;
use SConcur\Exceptions\Fork\ForkTaskException;
use SConcur\Exceptions\Fork\ForkGroupStateException;
use SConcur\Process\Dto\ForkResult;
use SConcur\Process\ProcessControl;
use SConcur\Process\ProcessSignalEnum;
use SConcur\Scheduler\Scheduler;
use SConcur\WaitGroup;
use Throwable;

/** @internal One child and its bounded result channel; never starts a runtime in the parent. */
class ForkTask
{
    protected string $buffer = '';

    protected bool $exited = false;

    protected ?int $exitCode = null;

    protected ?int $signal = null;

    protected int $startedAtNs;

    protected function __construct(
        protected string $taskKey,
        protected ForkResult $forkResult,
        protected int $timeoutMs,
        protected int $maxResultBytes,
    ) {
        $this->startedAtNs = hrtime(true);
    }

    /** @param Closure(): mixed $callback */
    public static function launch(
        string $taskKey,
        Closure $callback,
        int $timeoutMs,
        int $maxResultBytes,
    ): self {
        if (Scheduler::hasLiveCoroutines()) {
            throw new ForkGroupStateException('ForkGroup requires a parent without live SConcur coroutines');
        }

        $forkResult = ProcessControl::fork(
            captureOutput: true,
            result: true,
        );

        if ($forkResult->isChild()) {
            $exitCode = 255;

            try {
                self::runChild(
                    taskKey: $taskKey,
                    callback: $callback,
                    forkResult: $forkResult,
                    maxResultBytes: $maxResultBytes,
                );

                $exitCode = 0;
            } finally {
                // Never unwind into the parent's inherited coordinator frames.
                ProcessControl::exit($exitCode);
            }
        }

        return new self(
            taskKey: $taskKey,
            forkResult: $forkResult,
            timeoutMs: $timeoutMs,
            maxResultBytes: $maxResultBytes,
        );
    }

    /** Polls fairly: a child writing continuously must not starve its siblings or deadlines. */
    public function poll(): bool
    {
        if (!$this->exited) {
            foreach (ProcessControl::reap([$this->forkResult->pid]) as $exit) {
                $this->exited   = true;
                $this->exitCode = $exit->exitCode;
                $this->signal   = $exit->signal;
            }
        }

        $outputPending = false;

        foreach ([
            [$this->forkResult->stdout, STDOUT],
            [$this->forkResult->stderr, STDERR],
        ] as [$source, $destination]) {
            if (is_resource($source)) {
                $output = self::readAvailable($source);

                if ($output !== '') {
                    fwrite($destination, $output);

                    $outputPending = true;
                }
            }
        }

        $chunk = self::readAvailable($this->forkResult->result);
        $this->buffer .= $chunk;

        if (strlen($this->buffer) > $this->maxResultBytes + 4) {
            throw new ForkTaskException(
                taskKey: $this->taskKey,
                message: 'The child exceeded maxResultBytes',
            );
        }

        if (!$this->exited && $this->timeoutMs > 0
            && hrtime(true) - $this->startedAtNs >= $this->timeoutMs * 1_000_000) {
            throw new ForkTaskException(
                taskKey: $this->taskKey,
                message: sprintf('Fork task %s exceeded its %d ms deadline', $this->taskKey, $this->timeoutMs),
            );
        }

        // Once reaped, all the child's writes are visible. Drain the remaining chunks
        // without waiting for EOF: a subprocess it started might still hold a pipe.
        return $this->exited && !$outputPending && $chunk === '';
    }

    public function result(): mixed
    {
        if ($this->exitCode !== 0 || $this->signal !== null) {
            throw new ForkTaskException(
                taskKey: $this->taskKey,
                message: sprintf(
                    'Fork task %s exited with code %s, signal %s',
                    $this->taskKey,
                    $this->exitCode ?? 'none',
                    $this->signal ?? 'none',
                ),
            );
        }

        $length = strlen($this->buffer) >= 4 ? unpack('Nlength', substr($this->buffer, 0, 4)) : false;

        if ($length === false || $length['length'] !== strlen($this->buffer) - 4) {
            throw new ForkTaskException(
                taskKey: $this->taskKey,
                message: 'The child exited without a complete result',
            );
        }

        /** @var array{ok: bool, value?: mixed, class?: string, message?: string, trace?: string} $envelope */
        $envelope = unserialize(substr($this->buffer, 4), ['allowed_classes' => false]);

        if (!$envelope['ok']) {
            throw new ForkTaskException(
                taskKey: $this->taskKey,
                message: $envelope['message'] ?? 'The child failed',
                remoteClass: $envelope['class'] ?? null,
                remoteTrace: $envelope['trace'] ?? null,
            );
        }

        return $envelope['value'] ?? null;
    }

    public function stop(): void
    {
        if (!$this->exited) {
            // Reap before signalling: a pid already reaped must never be signalled again.
            foreach (ProcessControl::reap([$this->forkResult->pid]) as $exit) {
                $this->exited = true;
            }

            if (!$this->exited) {
                ProcessControl::kill(
                    pid: $this->forkResult->pid,
                    signal: ProcessSignalEnum::Kill,
                );

                $this->awaitExit();

                $this->exited = true;
            }
        }

        foreach ([$this->forkResult->stdout, $this->forkResult->stderr, $this->forkResult->result] as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** @param resource|null $stream */
    protected static function readAvailable(mixed $stream): string
    {
        $buffer = '';

        if (is_resource($stream)) {
            while (strlen($buffer) < 65_536) {
                $chunk = fread($stream, 65_536 - strlen($buffer));

                if ($chunk === false || $chunk === '') {
                    break;
                }

                $buffer .= $chunk;
            }
        }

        return $buffer;
    }

    protected function awaitExit(): void
    {
        do {
            usleep(1000);

            $exits = ProcessControl::reap([$this->forkResult->pid]);
        } while ($exits === []);
    }

    /** @param Closure(): mixed $callback */
    protected static function runChild(
        string $taskKey,
        Closure $callback,
        ForkResult $forkResult,
        int $maxResultBytes,
    ): void {
        Extension::forgetInherited();
        Scheduler::forgetSupervision();

        try {
            $waitGroup = WaitGroup::create();
            $key       = $waitGroup->add(
                callback: $callback,
            );
            $value = $waitGroup->waitResults()[$key];

            self::validateValue(
                taskKey: $taskKey,
                value: $value,
            );

            $payload = serialize([
                'ok'    => true,
                'value' => $value,
            ]);

            if (strlen($payload) > $maxResultBytes) {
                throw new ForkTaskException(
                    taskKey: $taskKey,
                    message: 'The serialized result exceeds maxResultBytes',
                );
            }
        } catch (Throwable $exception) {
            $cause = $exception->getPrevious() ?? $exception;

            $payload = serialize([
                'ok'      => false,
                'class'   => $cause::class,
                'message' => substr($cause->getMessage(), 0, min(4096, intdiv($maxResultBytes, 4))),
                'trace'   => substr($cause->getTraceAsString(), 0, min(8192, intdiv($maxResultBytes, 2))),
            ]);
        }

        $stream = $forkResult->result;

        if (!is_resource($stream) || strlen($payload) > $maxResultBytes) {
            throw new ForkTaskException(
                taskKey: $taskKey,
                message: 'The child could not write its result',
            );
        }

        stream_set_blocking($stream, true);

        $frame  = pack('N', strlen($payload)) . $payload;
        $offset = 0;

        while ($offset < strlen($frame)) {
            $written = @fwrite($stream, substr($frame, $offset, 65_536));

            if ($written === false || $written === 0) {
                throw new ForkTaskException(
                    taskKey: $taskKey,
                    message: 'The child result pipe closed',
                );
            }

            $offset += $written;
        }

        fclose($stream);
    }

    protected static function validateValue(string $taskKey, mixed $value, int $depth = 0): void
    {
        if ($depth > 64 || ($value !== null && !is_scalar($value) && !is_array($value))) {
            throw new ForkTaskException(
                taskKey: $taskKey,
                message: 'A fork result must contain only scalars, null and arrays with at most 64 levels',
            );
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                self::validateValue(
                    taskKey: $taskKey,
                    value: $item,
                    depth: $depth + 1,
                );
            }
        }
    }
}
