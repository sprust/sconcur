<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Features\Pgsql;

use SConcur\Features\Pgsql\Connection;
use SConcur\Tests\Feature\BaseTestCase;
use SConcur\Tests\Impl\TestPgsqlResolver;
use Throwable;

class PgsqlErrorTest extends BaseTestCase
{
    protected Connection $connection;

    protected string $table = 'sconcur_error_test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = TestPgsqlResolver::getConnection();

        $this->connection->exec(sql: "DROP TABLE IF EXISTS {$this->table}");
        $this->connection->exec(
            sql: "CREATE TABLE {$this->table} (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL)",
        );
    }

    protected function tearDown(): void
    {
        $this->connection->exec(sql: "DROP TABLE IF EXISTS {$this->table}");

        parent::tearDown();
    }

    public function testExecSyntaxErrorFails(): void
    {
        $exception = $this->catch(function (): void {
            $this->connection->exec(sql: 'INSERT INTO nope_nope_nope (x) VALUES (1)');
        });

        $this->assertSqlException($exception);
    }

    public function testQuerySyntaxErrorFails(): void
    {
        $exception = $this->catch(function (): void {
            $this->connection->fetchAll(sql: 'SELECT this is not valid sql');
        });

        $this->assertSqlException($exception);
    }

    public function testConstraintViolationFailsAndConnectionStaysUsable(): void
    {
        $this->connection->exec(
            sql: "INSERT INTO {$this->table} (id, name) VALUES ($1, $2)",
            bindings: [1, 'first'],
        );

        $exception = $this->catch(function (): void {
            $this->connection->exec(
                sql: "INSERT INTO {$this->table} (id, name) VALUES ($1, $2)",
                bindings: [1, 'duplicate'],
            );
        });

        $this->assertSqlException($exception);

        // The connection (pool) is still usable after a failed statement.
        $rows = $this->connection->fetchAll(sql: "SELECT name FROM {$this->table}");

        self::assertCount(1, $rows);
        self::assertSame('first', $rows[0]['name']);
    }

    public function testStatementTimeoutFails(): void
    {
        $connection = TestPgsqlResolver::getConnection(timeoutMs: 500);

        $startedAt = microtime(true);

        $exception = $this->catch(function () use ($connection): void {
            $connection->fetchAll(sql: 'SELECT pg_sleep(5)');
        });

        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $this->assertSqlException($exception);

        self::assertLessThan(
            4000,
            $elapsedMs,
            "Statement timeout did not abort the query, took {$elapsedMs}ms",
        );
    }

    public function testUnreachableServerFailsFast(): void
    {
        // RFC 5737 TEST-NET-1: not routed, so a connect attempt hangs rather than
        // being refused — the deadline must bound it.
        $connection = new Connection(
            dsn: 'postgres://sc_user:_sc_password_567@192.0.2.1:5432/u_test?sslmode=disable&connect_timeout=1',
            timeoutMs: 3000,
        );

        $startedAt = microtime(true);

        $exception = $this->catch(function () use ($connection): void {
            $connection->fetchAll(sql: 'SELECT 1');
        });

        $elapsedMs = (microtime(true) - $startedAt) * 1000;

        $this->assertSqlException($exception);

        self::assertLessThan(
            10000,
            $elapsedMs,
            "Unreachable server should fail fast, took {$elapsedMs}ms",
        );
    }

    public function testTransactionStatementErrorThenRollback(): void
    {
        $transaction = $this->connection->begin();

        $transaction->exec(
            sql: "INSERT INTO {$this->table} (id, name) VALUES ($1, $2)",
            bindings: [1, 'ok'],
        );

        $exception = $this->catch(function () use ($transaction): void {
            $transaction->exec(sql: 'INSERT INTO totally_missing_table (x) VALUES (1)');
        });

        $this->assertSqlException($exception);

        // After a failed statement the transaction can still be rolled back, and
        // nothing it wrote is persisted.
        $transaction->rollback();

        $rows = $this->connection->fetchAll(sql: "SELECT id FROM {$this->table}");

        self::assertCount(0, $rows);
    }

    public function testTransactionAbortedAfterErrorUntilRollback(): void
    {
        $transaction = $this->connection->begin();

        $transaction->exec(
            sql: "INSERT INTO {$this->table} (id, name) VALUES ($1, $2)",
            bindings: [1, 'ok'],
        );

        // Trigger an error inside the transaction.
        $this->catch(function () use ($transaction): void {
            $transaction->exec(sql: 'SELECT * FROM totally_missing_table');
        });

        // PostgreSQL-specific: the transaction is now aborted, so any further
        // statement fails ("current transaction is aborted") until rollback.
        $aborted = $this->catch(function () use ($transaction): void {
            $transaction->fetchAll(sql: 'SELECT 1');
        });

        $this->assertSqlException($aborted);

        $transaction->rollback();

        // The connection is usable again after rollback, and nothing was persisted.
        $rows = $this->connection->fetchAll(sql: "SELECT id FROM {$this->table}");

        self::assertCount(0, $rows);
    }

    public function testBinaryWithNulByteFailsOnUtf8(): void
    {
        // Documented limitation: a binding is sent as a text parameter, so PostgreSQL
        // rejects invalid UTF-8 — binary data containing NUL bytes cannot be bound
        // directly (encode it, e.g. hex/base64). This locks that behaviour.
        $exception = $this->catch(function (): void {
            $this->connection->fetchAll(
                sql: 'SELECT $1::bytea AS value',
                bindings: ["\x00\x01binary"],
            );
        });

        $this->assertSqlException($exception);
    }

    /**
     * The simple protocol runs every statement the string holds, and a cursor
     * carries one column list for its whole stream, so the rows of a second
     * SELECT could only reach PHP labelled with the first one's column names.
     */
    public function testAStackedSelectIsRefused(): void
    {
        $exception = $this->catch(function (): void {
            $this->connection->fetchAll(sql: 'SELECT 1 AS a; SELECT 2 AS b');
        });

        self::assertNotNull($exception, 'A statement with two result sets should be refused');
        self::assertStringContainsString('more than one result set', $exception->getMessage());
    }

    /**
     * Bindings become literals before the statement is sent, so a stacked
     * SELECT carrying them is refused the same way.
     */
    public function testAStackedSelectWithBindingsIsRefused(): void
    {
        $exception = $this->catch(function (): void {
            $this->connection->fetchAll(
                sql: 'SELECT $1::int AS a; SELECT 2 AS b',
                bindings: [1],
            );
        });

        self::assertNotNull($exception, 'A statement with two result sets should be refused');
        self::assertStringContainsString('more than one result set', $exception->getMessage());
    }

    public function testAStackedSelectIsRefusedInsideATransaction(): void
    {
        $transaction = $this->connection->begin();

        try {
            $exception = $this->catch(function () use ($transaction): void {
                $transaction->fetchAll(sql: 'SELECT 1 AS a; SELECT 2 AS b');
            });
        } finally {
            $transaction->rollback();
        }

        self::assertNotNull($exception, 'A statement with two result sets should be refused');
        self::assertStringContainsString('more than one result set', $exception->getMessage());
    }

    public function testASingleSelectAfterOtherStatementsIsServed(): void
    {
        $rows = $this->connection->fetchAll(
            sql: "INSERT INTO {$this->table} (id, name) VALUES (7, 'seven'); "
                . "SELECT name FROM {$this->table} WHERE id = 7",
        );

        self::assertSame([['name' => 'seven']], $rows);
    }

    public function testTrailingLineCommentWithBindingsStillExecutes(): void
    {
        $rows = $this->connection->fetchAll(
            sql: 'SELECT $1::int AS val -- trailing comment',
            bindings: [42],
        );

        self::assertSame([['val' => 42]], $rows);
    }

    public function testFailedParameterizedQueriesDoNotLeakPreparedStatements(): void
    {
        $host     = $_ENV['POSTGRES_HOST'];
        $port     = $_ENV['POSTGRES_PORT'];
        $database = $_ENV['POSTGRES_DB'];
        $user     = $_ENV['POSTGRES_USER'];
        $password = $_ENV['POSTGRES_PASSWORD'];

        $connection = new Connection(
            dsn: "postgres://$user:$password@$host:$port/$database?sslmode=disable&application_name=sconcur_dealloc_test",
            maxOpenConns: 1,
            maxIdleConns: 1,
        );

        for ($index = 0; $index < 5; $index++) {
            $exception = $this->catch(static function () use ($connection): void {
                $connection->fetchAll(
                    sql: 'SELECT 1 / $1::int',
                    bindings: [0],
                );
            });

            self::assertNotNull($exception);
        }

        $rows = $connection->fetchAll(
            sql: "SELECT count(*) AS leaked FROM pg_prepared_statements WHERE name LIKE 'sconcur_%'",
        );

        self::assertSame([['leaked' => 0]], $rows);
    }

    public function testRowsResultIsNotValidBeforeRewind(): void
    {
        $result = $this->connection->query(sql: 'SELECT 1 AS a');

        self::assertFalse($result->valid());

        $rows = iterator_to_array($result, preserve_keys: false);

        self::assertSame([['a' => 1]], $rows);
    }

    public function testTrailingDollarQuoteSuffixesRoundTripSafely(): void
    {
        foreach (['$sc', 'hello$sc', '$sc$$scc', '$sc$sc', '$sccc'] as $sample) {
            $rows = $this->connection->fetchAll(
                sql: 'SELECT $1::text AS val',
                bindings: [$sample],
            );

            self::assertSame([['val' => $sample]], $rows);
        }
    }

    public function testFailedRewindLeavesRowsResultInvalid(): void
    {
        $result = $this->connection->query(sql: 'SELECT * FROM totally_missing_table_for_rewind');

        $exception = $this->catch(static function () use ($result): void {
            $result->rewind();
        });

        self::assertNotNull($exception);
        self::assertFalse($result->valid());

        // Safe no-op when already invalid.
        $result->next();

        self::assertFalse($result->valid());
    }

    public function testEarlyBreakOnParameterizedQueryDoesNotLeakPreparedStatements(): void
    {
        $host     = $_ENV['POSTGRES_HOST'];
        $port     = $_ENV['POSTGRES_PORT'];
        $database = $_ENV['POSTGRES_DB'];
        $user     = $_ENV['POSTGRES_USER'];
        $password = $_ENV['POSTGRES_PASSWORD'];

        $connection = new Connection(
            dsn: "postgres://$user:$password@$host:$port/$database?sslmode=disable&application_name=sconcur_break_dealloc",
            maxOpenConns: 1,
            maxIdleConns: 1,
        );

        for ($index = 0; $index < 3; $index++) {
            $result = $connection->query(
                sql: 'SELECT g AS val FROM generate_series(1, $1::int) AS g',
                bindings: [200],
                batchSize: 5,
            );

            foreach ($result as $row) {
                self::assertSame(1, $row['val']);

                break;
            }
        }

        unset($result);

        $rows = $connection->fetchAll(
            sql: "SELECT count(*) AS leaked FROM pg_prepared_statements WHERE name LIKE 'sconcur_%'",
        );

        self::assertSame([['leaked' => 0]], $rows);
    }

    protected function catch(callable $callback): ?Throwable
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    protected function assertSqlException(?Throwable $exception): void
    {
        self::assertNotNull($exception, 'Expected a SQL error to be thrown.');

        self::assertStringContainsString(
            'pgsql:',
            $exception->getMessage(),
            "Unexpected exception message: {$exception->getMessage()}",
        );
    }
}
