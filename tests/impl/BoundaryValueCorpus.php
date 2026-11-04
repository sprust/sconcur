<?php

declare(strict_types=1);

namespace SConcur\Tests\Impl;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use SConcur\Features\Mongodb\Bson\Binary;
use SConcur\Features\Mongodb\Bson\Decimal128;
use SConcur\Features\Mongodb\Bson\Int64;
use SConcur\Features\Mongodb\Bson\ObjectId;
use SConcur\Features\Mongodb\Bson\UTCDateTime;
use stdClass;

/** Reproducible input for both the zval reader and the result builder. */
class BoundaryValueCorpus
{
    /** @return iterable<string, mixed> */
    public static function cases(): iterable
    {
        yield 'scalar kinds and binary strings' => [
            null,
            true,
            false,
            -2147483648,
            2147483647,
            -0.0,
            INF,
            -INF,
            NAN,
            '',
            '123',
            "\xff\x00\xfe",
        ];

        $sharedObject = new Binary(
            data: "\0shared\xff",
            type: Binary::TYPE_GENERIC,
        );

        yield 'repeated object has no shared identity across the boundary' => [
            $sharedObject,
            $sharedObject,
        ];

        yield 'empty and numeric keys' => [
            ''                        => null,
            '-'                       => false,
            '0'                       => 'zero',
            '-1'                      => 'negative',
            '01'                      => 'leading zero',
            '+1'                      => 'plus',
            '-0'                      => 'minus zero',
            '9223372036854775808'     => 'past signed maximum',
            '-9223372036854775809'    => 'past signed minimum',
            PHP_INT_MAX               => 'maximum integer key',
            PHP_INT_MIN               => 'minimum integer key',
        ];

        $shared               = ['' => "shared\0value"];
        $references           = [];
        $references['first']  = &$shared;
        $references['second'] = &$shared;

        yield 'shared references are read as independent values' => $references;
        yield 'plain object and empty document' => (object) [
            'nested' => (object) ['' => 42],
            'empty'  => (object) [],
        ];
        yield 'wide map grows the destination hash table' => array_combine(
            array_map(static fn(int $index): string => 'key-' . $index, range(0, 1023)),
            array_map(static fn(int $index): array => ['' => $index], range(0, 1023)),
        );

        foreach ([
            17,
            104729,
            2147483647,
        ] as $seed) {
            $randomizer = new Randomizer(
                engine: new Xoshiro256StarStar(
                    seed: $seed,
                ),
            );

            for ($index = 0; $index < 40; $index++) {
                yield "seed=$seed case=$index" => self::value(
                    randomizer: $randomizer,
                    depth: 0,
                );
            }
        }
    }

    public static function expected(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = (array) $value;
        }

        if (is_array($value)) {
            $items = [];

            foreach ($value as $key => $item) {
                $items[$key] = self::expected($item);
            }

            return $items;
        }

        if (is_string($value) && preg_match('//u', $value) !== 1) {
            return new Binary(
                data: $value,
                type: Binary::TYPE_GENERIC,
            );
        }

        return is_object($value) ? clone $value : $value;
    }

    protected static function value(Randomizer $randomizer, int $depth): mixed
    {
        $kind = $randomizer->getInt(0, $depth < 5 ? 15 : 11);

        if ($kind < 12) {
            return match ($kind) {
                0       => null,
                1       => (bool) $randomizer->getInt(0, 1),
                2       => $randomizer->getInt(-2147483648, 2147483647),
                3       => $randomizer->getInt(-100000, 100000) / 8,
                4       => '',
                5       => "bytes\0with\0nulls",
                6       => "Unicode: \u{0430}\u{1F600}",
                7       => new Binary(
                    data: $randomizer->getBytes(32),
                    type: Binary::TYPE_GENERIC,
                ),
                8       => new Int64((string) $randomizer->getInt(PHP_INT_MIN, PHP_INT_MAX)),
                9       => new ObjectId(
                    id: bin2hex($randomizer->getBytes(12)),
                ),
                10      => new UTCDateTime(
                    milliseconds: $randomizer->getInt(-2000000000000, 2000000000000),
                ),
                default => new Decimal128('12345678901234567890.125'),
            };
        }

        $items = [];
        $keys  = ['', '-', '01', '+1', '-0', '9223372036854775808', 'name', '12'];
        $count = $randomizer->getInt(0, 8);

        for ($index = 0; $index < $count; $index++) {
            $key         = $kind === 12 ? $index : $keys[$randomizer->getInt(0, count($keys) - 1)];
            $items[$key] = self::value(
                randomizer: $randomizer,
                depth: $depth + 1,
            );
        }

        return $kind === 15 ? (object) $items : $items;
    }
}
