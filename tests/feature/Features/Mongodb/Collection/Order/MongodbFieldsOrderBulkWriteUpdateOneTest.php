<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Features\Mongodb\Collection\Order;

use SConcur\Tests\Feature\Features\Mongodb\Collection\BaseMongodbOrderTestCase;

/**
 * MongoDB's `$set` update operator sorts top-level fields lexicographically on the
 * server side, while preserving key insertion order inside each nested subdocument.
 */
class MongodbFieldsOrderBulkWriteUpdateOneTest extends BaseMongodbOrderTestCase
{
    public function test(): void
    {
        $this->insertDocument($this->document);

        $document = $this->sconcurCollection->findOne(
            filter: [],
            projection: [
                '_id' => 0,
            ],
        );

        self::assertNotNull($document);
        self::assertCount($this->keysCount, $document);

        foreach ($this->keys as $rootKey) {
            self::assertArrayHasKey($rootKey, $document);

            $nestedDocumentKeys = array_keys($document[$rootKey]);

            foreach ($this->keys as $nestedIndex => $nestedKey) {
                self::assertSame(
                    $nestedKey,
                    $nestedDocumentKeys[$nestedIndex],
                    "Failed asserting nested key [$rootKey.$nestedKey] at index [$nestedKey]",
                );
            }
        }
    }

    protected function getCollectionName(): string
    {
        return 'bulkWrite_UpdateOne';
    }

    protected function insertDocument(array $document): void
    {
        $this->sconcurCollection->bulkWrite(
            [
                [
                    'updateOne' => [
                        [],
                        ['$set'   => $document],
                        ['upsert' => true],
                    ],
                ],
            ],
        );
    }
}
