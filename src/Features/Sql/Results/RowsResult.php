<?php

declare(strict_types=1);

namespace SConcur\Features\Sql\Results;

use Iterator;
use SConcur\Dto\TaskResultDto;
use SConcur\Exceptions\UnexpectedResponseFormatException;
use SConcur\Features\FeatureExecutor;
use SConcur\State;
use SConcur\Transport\PayloadInterface;
use Throwable;

/**
 * Streaming cursor over a SELECT result: each batch of rows is pulled from the extension side
 * on demand (FeatureExecutor::next), so a large result set is never buffered
 * whole in the extension. Each row is an associative array (column => value).
 *
 * Mirrors Mongodb\Results\IteratorResult; a batch arrives as the list of row
 * arrays the core built.
 *
 * @implements Iterator<int, array<string, mixed>>
 */
class RowsResult implements Iterator
{
    protected ?string $taskKey;

    /**
     * @var array<int, mixed>|null
     */
    protected ?array $items;
    protected int $itemIndex;
    protected int $globalIndex;
    protected mixed $currentKey;
    protected mixed $currentValue;

    protected bool $isLastBatch;
    protected bool $isFinished;

    public function __construct(
        protected PayloadInterface $payload,
    ) {
        $this->resetProperties();
    }

    public function current(): mixed
    {
        return $this->currentValue;
    }

    public function next(): void
    {
        if ($this->isFinished) {
            return;
        }

        try {
            if ($this->items === null) {
                if ($this->isLastBatch) {
                    $this->isFinished = true;

                    return;
                }

                $taskResult = FeatureExecutor::next(
                    taskKey: $this->taskKey,
                );

                $this->setTaskResult($taskResult);
            }

            $this->nextItem();
        } catch (Throwable $exception) {
            $this->isFinished = true;

            throw $exception;
        }
    }

    public function key(): mixed
    {
        return $this->currentKey;
    }

    public function valid(): bool
    {
        return $this->isFinished === false;
    }

    public function rewind(): void
    {
        $this->releaseTask();

        $this->resetProperties();

        $taskResult = FeatureExecutor::exec(
            payload: $this->payload,
        );

        $this->taskKey = $taskResult->key;

        $this->setTaskResult($taskResult);

        $this->isFinished = false;

        try {
            $this->nextItem();
        } catch (Throwable $exception) {
            $this->isFinished = true;

            throw $exception;
        }
    }

    protected function setTaskResult(TaskResultDto $taskResult): void
    {
        $this->isLastBatch = !$taskResult->hasNext;
        $this->items       = self::rows($taskResult);
        $this->itemIndex   = 0;
    }

    /**
     * The batch as the core built it: a list of rows, or a loud failure, because a
     * corrupt batch read as "no rows" would end the iteration as if it were complete.
     *
     * @return array<int, mixed>
     */
    protected static function rows(TaskResultDto $taskResult): array
    {
        if (!is_array($taskResult->payload)) {
            throw new UnexpectedResponseFormatException(
                message: 'The SQL rows batch is not a list.',
            );
        }

        return $taskResult->payload;
    }

    protected function nextItem(): void
    {
        while (true) {
            if ($this->items !== null && isset($this->items[$this->itemIndex])) {
                $this->currentKey   = $this->globalIndex;
                $this->currentValue = $this->items[$this->itemIndex];
                ++$this->globalIndex;
                ++$this->itemIndex;

                if (!isset($this->items[$this->itemIndex])) {
                    $this->items = null;
                }

                return;
            }

            $this->items = null;

            if ($this->isLastBatch) {
                $this->isFinished = true;

                return;
            }

            $taskResult = FeatureExecutor::next(
                taskKey: $this->taskKey,
            );

            $this->setTaskResult($taskResult);
        }
    }

    protected function resetProperties(): void
    {
        $this->taskKey      = null;
        $this->items        = null;
        $this->itemIndex    = 0;
        $this->globalIndex  = 0;
        $this->currentKey   = null;
        $this->currentValue = null;
        $this->isLastBatch  = false;
        $this->isFinished   = true;
    }

    /**
     * Releases the synchronous flow owning the cursor when the iterator is
     * abandoned before exhaustion (early break). No-op in async mode and after
     * normal completion.
     */
    protected function releaseTask(): void
    {
        if ($this->taskKey !== null) {
            State::releaseSyncTaskFlow($this->taskKey);
        }
    }

    public function __destruct()
    {
        $this->releaseTask();
    }
}
