<?php

declare(strict_types=1);

namespace SConcur\Features\Mongodb\Results;

use SConcur\Features\Mongodb\Bson\Int64;
use SConcur\Features\Mongodb\Bson\ObjectId;

readonly class InsertOneResult
{
    public function __construct(
        public ObjectId|Int64|string|int|float|null $insertedId,
    ) {
    }
}
