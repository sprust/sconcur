<?php

declare(strict_types=1);

namespace SConcur\Features\Mongodb\Payloads\Dto;

use SensitiveParameter;

readonly class Connection
{
    public function __construct(
        #[SensitiveParameter]
        public string $uri,
        public string $databaseName,
        public string $collectionName,
        public int $timeoutMs,
        public int $serverSelectionTimeoutMs,
    ) {
    }
}
