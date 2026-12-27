<?php

declare(strict_types=1);

namespace SConcur\Features\Mongodb\Payloads;

use SConcur\Features\Mongodb\Exceptions\InvalidMongodbBulkWriteOperationException;
use SConcur\Transport\PayloadParametersInterface;

readonly class BulkWritePayloadParameters implements PayloadParametersInterface
{
    /**
     * @param array<int, mixed> $operations
     */
    public function __construct(
        protected array $operations,
    ) {
    }

    public function getData(): array
    {
        return $this->prepareOperations();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function prepareOperations(): array
    {
        $preparedOperations = [];

        foreach ($this->operations as $operation) {
            if (!is_array($operation) || count($operation) !== 1) {
                throw new InvalidMongodbBulkWriteOperationException(
                    operationType: get_debug_type($operation),
                );
            }

            $type  = array_key_first($operation);
            $value = $operation[$type];

            if (!is_string($type) || !is_array($value)) {
                throw new InvalidMongodbBulkWriteOperationException(
                    operationType: (string) $type,
                );
            }

            $preparedOperations[] = [
                'type'  => $type,
                'model' => match ($type) {
                    'insertOne' => [
                        'document' => self::requireArrayArg(type: $type, value: $value, index: 0),
                    ],
                    'updateOne', 'updateMany' => [
                        'filter' => self::requireArrayArg(type: $type, value: $value, index: 0),
                        'update' => self::requireArrayArg(type: $type, value: $value, index: 1),
                        'upsert' => self::boolOption(value: $value, index: 2, key: 'upsert'),
                    ],
                    'deleteOne', 'deleteMany' => [
                        'filter' => self::requireArrayArg(type: $type, value: $value, index: 0),
                    ],
                    'replaceOne' => [
                        'filter'      => self::requireArrayArg(type: $type, value: $value, index: 0),
                        'replacement' => self::requireArrayArg(type: $type, value: $value, index: 1),
                        'upsert'      => self::boolOption(value: $value, index: 2, key: 'upsert'),
                    ],
                    default => throw new InvalidMongodbBulkWriteOperationException(
                        operationType: $type,
                    )
                },
            ];
        }

        return $preparedOperations;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    protected static function requireArrayArg(string $type, array $value, int $index): array
    {
        if (!array_key_exists($index, $value) || !is_array($value[$index])) {
            throw new InvalidMongodbBulkWriteOperationException(
                operationType: sprintf('%s[%d]', $type, $index),
            );
        }

        return $value[$index];
    }

    /**
     * @param array<mixed> $value
     */
    protected static function boolOption(array $value, int $index, string $key): bool
    {
        if (!array_key_exists($index, $value) || !is_array($value[$index])) {
            return false;
        }

        return (bool) ($value[$index][$key] ?? false);
    }
}
