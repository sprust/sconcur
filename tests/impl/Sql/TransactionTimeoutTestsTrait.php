<?php

declare(strict_types=1);

namespace SConcur\Tests\Impl\Sql;

use PHPUnit\Framework\Attributes\DataProvider;
use SConcur\Exceptions\TaskExecutionException;
use SConcur\Features\Sql\Connection;
use SConcur\Features\Sleeper\Sleeper;
use SConcur\WaitGroup;

trait TransactionTimeoutTestsTrait
{
    abstract protected function timeoutConnection(): Connection;

    abstract protected function slowStatement(): string;

    abstract protected function cursorStatement(): string;

    abstract protected function unresponsiveConnection(string $address): Connection;

    public function testBeginTimesOutWhenTheServerNeverAnswers(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');

        self::assertNotFalse($listener);

        $address = stream_socket_get_name($listener, false);

        self::assertNotFalse($address);

        $connection = $this->unresponsiveConnection($address);
        $startedAt  = microtime(true);

        try {
            $connection->begin();
            self::fail('begin must also bound connection establishment');
        } catch (TaskExecutionException $exception) {
            self::assertStringContainsString('timeout', $exception->getMessage());
            self::assertLessThan(2, microtime(true) - $startedAt);
        } finally {
            fclose($listener);
        }
    }

    /** @return array<string, array{string}> */
    public static function finalizers(): array
    {
        return [
            'commit'   => ['commit'],
            'rollback' => ['rollback'],
        ];
    }

    public function testBeginTimesOutWaitingForAnOccupiedPoolAndTheSlotIsReusable(): void
    {
        $connection  = $this->timeoutConnection();
        $transaction = $connection->begin();
        $startedAt   = microtime(true);

        try {
            $connection->begin();
            self::fail('begin must respect timeoutMs while another transaction owns the only connection');
        } catch (TaskExecutionException $exception) {
            self::assertStringContainsString('timeout', $exception->getMessage());
            self::assertLessThan(2, microtime(true) - $startedAt);
        } finally {
            $transaction->rollback();
        }

        $replacement = $connection->begin();

        self::assertSame(
            42,
            $replacement->fetchAll(
                sql: 'SELECT 42 AS answer',
            )[0]['answer'],
        );

        $replacement->rollback();
    }

    #[DataProvider('finalizers')]
    public function testTransactionQueryTimesOutAndFailedFinalizerReleasesTheHolder(string $finalizer): void
    {
        $connection  = $this->timeoutConnection();
        $transaction = $connection->begin();
        $startedAt   = microtime(true);

        try {
            $transaction->fetchAll(
                sql: $this->slowStatement(),
            );
            self::fail('a SELECT inside a transaction must respect timeoutMs');
        } catch (TaskExecutionException $exception) {
            self::assertStringContainsString('timeout', $exception->getMessage());
            self::assertLessThan(2, microtime(true) - $startedAt);
        } finally {
            try {
                if ($finalizer === 'commit') {
                    $transaction->commit();
                } else {
                    $transaction->rollback();
                }
            } catch (TaskExecutionException $exception) {
                // A driver may still be reading the cancelled statement's reply.
                // Its finalizer has the same budget and must release the holder.
                self::assertStringContainsString('timeout', $exception->getMessage());
            }
        }

        self::assertLessThan(0.8, microtime(true) - $startedAt, 'finalizing must also respect timeoutMs');
        $this->assertNoTasksCount();

        // Cancelling a client future does not kill the server-side statement.
        // Let its one-second sleep end before checking the single-slot pool.
        usleep(1_100_000);

        self::assertSame(
            42,
            $connection->fetchAll(
                sql: 'SELECT 42 AS answer',
            )[0]['answer'],
        );
    }

    public function testTransactionCursorKeepsItsDeadlineAcrossBatches(): void
    {
        $transaction = $this->timeoutConnection()->begin();
        $rowsRead    = 0;

        try {
            $rowsResult = $transaction->query(
                sql: $this->cursorStatement(),
                batchSize: 1,
            );

            foreach ($rowsResult as $row) {
                $rowsRead++;

                if ($rowsRead === 1) {
                    usleep(300_000);
                }
            }

            self::fail('pulling another batch must not reset the query deadline');
        } catch (TaskExecutionException $exception) {
            self::assertStringContainsString('timeout', $exception->getMessage());
            self::assertGreaterThan(0, $rowsRead);
            self::assertLessThan(300, $rowsRead);
        } finally {
            $transaction->rollback();
        }
    }

    public function testStoppingATransactionQueryReleasesItsTasks(): void
    {
        $connection = $this->timeoutConnection();
        $waitGroup  = WaitGroup::create();
        $started    = false;

        $waitGroup->add(
            callback: function () use ($connection, &$started): void {
                $transaction = $connection->begin();
                $started     = true;

                $transaction->fetchAll(
                    sql: $this->slowStatement(),
                );
            },
        );

        $waitGroup->add(
            callback: function () use ($waitGroup, &$started): void {
                while (!$started) {
                    Sleeper::usleep(
                        microseconds: 1_000,
                    );
                }

                $waitGroup->stop();
            },
        );

        $waitGroup->waitAll();

        self::assertTrue($started);
        $this->assertNoTasksCount();
    }
}
