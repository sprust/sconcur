<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Features\Mysql;

use SConcur\Features\Sql\Connection;
use SConcur\Features\Mysql\Connection as DriverConnection;
use SConcur\Tests\Feature\BaseTestCase;
use SConcur\Tests\Impl\Sql\TransactionTimeoutTestsTrait;
use SConcur\Tests\Impl\TestMysqlResolver;

class MysqlTransactionTimeoutTest extends BaseTestCase
{
    use TransactionTimeoutTestsTrait;

    protected function timeoutConnection(): Connection
    {
        return TestMysqlResolver::getConnection(
            timeoutMs: 150,
            maxOpenConns: 1,
        );
    }

    protected function slowStatement(): string
    {
        return 'SELECT SLEEP(1)';
    }

    protected function cursorStatement(): string
    {
        return 'WITH RECURSIVE numbers AS ('
            . 'SELECT 1 AS number UNION ALL SELECT number + 1 FROM numbers WHERE number < 300'
            . ') SELECT number FROM numbers';
    }

    protected function unresponsiveConnection(string $address): Connection
    {
        return new DriverConnection(
            dsn: "user:password@tcp($address)/test",
            timeoutMs: 150,
            maxOpenConns: 1,
        );
    }
}
