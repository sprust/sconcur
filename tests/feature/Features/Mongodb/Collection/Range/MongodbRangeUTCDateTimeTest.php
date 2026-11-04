<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Features\Mongodb\Collection\Range;

use DateMalformedStringException;
use SConcur\Features\Mongodb\Bson\UTCDateTime;
use SConcur\Tests\Feature\Features\Mongodb\Collection\BaseMongodbRangeTestCase;
use SConcur\Tests\Impl\TestMongodbResolver;

/**
 * @extends BaseMongodbRangeTestCase<UTCDateTime>
 */
class MongodbRangeUTCDateTimeTest extends BaseMongodbRangeTestCase
{
    protected function getType(): string
    {
        return 'dateTime';
    }

    protected function firstValue(): UTCDateTime
    {
        return TestMongodbResolver::getSconcurDateTime();
    }

    /**
     * @param UTCDateTime $value
     *
     * @throws DateMalformedStringException
     */
    protected function nextValue(mixed $value): UTCDateTime
    {
        return TestMongodbResolver::getSconcurDateTime(
            dateTime: (clone $value->toDateTime())->modify('+1 hour'),
        );
    }

    /**
     * @param UTCDateTime $value
     *
     * @throws DateMalformedStringException
     */
    protected function prevValue(mixed $value): UTCDateTime
    {
        return TestMongodbResolver::getSconcurDateTime(
            dateTime: (clone $value->toDateTime())->modify('-1 hour'),
        );
    }
}
