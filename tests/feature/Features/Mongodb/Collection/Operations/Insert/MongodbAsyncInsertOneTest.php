<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Features\Mongodb\Collection\Operations\Insert;

use MongoDB\BSON\UTCDateTime as DriverUTCDateTime;
use SConcur\Features\Mongodb\Bson\ObjectId;
use SConcur\Features\Mongodb\Bson\UTCDateTime;
use SConcur\Tests\Feature\Features\Mongodb\Collection\BaseMongodbAsyncTestCase;
use SConcur\Tests\Impl\TestMongodbResolver;

class MongodbAsyncInsertOneTest extends BaseMongodbAsyncTestCase
{
    protected DriverUTCDateTime $driverDateTime;

    protected string $fieldName;
    protected UTCDateTime $fieldValue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driverDateTime = TestMongodbResolver::getDriverDateTime();

        $this->fieldName  = uniqid();
        $this->fieldValue = TestMongodbResolver::getSconcurDateTime(
            dateTime: $this->driverDateTime->toDateTime(),
        );
    }

    protected function getCollectionName(): string
    {
        return 'insertOne';
    }

    protected function on_1_start(): void
    {
        $insertResult = $this->sconcurCollection->insertOne(
            document: [$this->fieldName => $this->fieldValue],
        );

        self::assertTrue(
            $insertResult->insertedId instanceof ObjectId,
        );
    }

    protected function on_1_middle(): void
    {
        $insertResult = $this->sconcurCollection->insertOne(
            document: [$this->fieldName => $this->fieldValue],
        );

        self::assertTrue(
            $insertResult->insertedId instanceof ObjectId,
        );
    }

    protected function on_2_start(): void
    {
        $this->on_1_start();
    }

    protected function on_2_middle(): void
    {
        $this->on_1_middle();
    }

    protected function on_iterate(): void
    {
        $this->sconcurCollection->insertOne(
            document: [$this->fieldName => $this->fieldValue],
        );
    }

    protected function on_exception(): void
    {
        // An array-valued _id is rejected by MongoDB (server-side error).
        $this->sconcurCollection->insertOne(
            document: ['_id' => [1, 2, 3]],
        );
    }

    protected function assertResult(array $results): void
    {
        self::assertEquals(
            6,
            $this->driverCollection->countDocuments([$this->fieldName => $this->driverDateTime]),
        );
    }
}
