<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Features\Pgsql;

use SConcur\Features\Sql\Connection;
use SConcur\Features\Pgsql\Connection as DriverConnection;
use SConcur\Tests\Feature\BaseTestCase;
use SConcur\Tests\Impl\Sql\TransactionTimeoutTestsTrait;
use SConcur\Tests\Impl\TestPgsqlResolver;

class PgsqlTransactionTimeoutTest extends BaseTestCase
{
    use TransactionTimeoutTestsTrait;

    protected function timeoutConnection(): Connection
    {
        return TestPgsqlResolver::getConnection(
            timeoutMs: 150,
            maxOpenConns: 1,
        );
    }

    protected function slowStatement(): string
    {
        return 'SELECT pg_sleep(1)';
    }

    protected function cursorStatement(): string
    {
        return 'SELECT generate_series(1, 300) AS number';
    }

    protected function unresponsiveConnection(string $address): Connection
    {
        return new DriverConnection(
            dsn: "postgres://user:password@$address/test",
            timeoutMs: 150,
            maxOpenConns: 1,
        );
    }
}
