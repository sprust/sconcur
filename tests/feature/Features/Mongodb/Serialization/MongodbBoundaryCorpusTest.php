<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Features\Mongodb\Serialization;

use SConcur\Tests\Feature\BaseTestCase;
use SConcur\Tests\Impl\BoundaryValueCorpus;
use SConcur\Tests\Impl\TestMongodbResolver;
use SConcur\WaitGroup;

class MongodbBoundaryCorpusTest extends BaseTestCase
{
    public function testGeneratedValuesSurviveSynchronousAndConcurrentRoundTrips(): void
    {
        $database  = TestMongodbResolver::getSconcurTestDatabase();
        $waitGroup = WaitGroup::create(
            maxConcurrency: 4,
        );

        foreach (BoundaryValueCorpus::cases() as $name => $value) {
            $check = static function () use ($database, $name, $value): void {
                $result = $database->command([
                    'aggregate' => 1,
                    'pipeline'  => [['$documents' => [['v' => ['$literal' => $value]]]]],
                    'cursor'    => (object) [],
                ]);

                // strict comparison checks scalar types and key order; object
                // identity is replaced with a comparison of class and fields.
                $expected = BoundaryValueCorpus::expected($value);

                self::assertSame(
                    serialize($expected),
                    serialize($result['cursor']['firstBatch'][0]['v']),
                    $name,
                );
            };

            $check();
            $waitGroup->add(
                callback: $check,
            );
        }

        $waitGroup->waitAll();
    }
}
