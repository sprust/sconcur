<?php

declare(strict_types=1);

namespace SConcur\Features\Mongodb\Bson;

use JsonSerializable;
use SConcur\Features\Mongodb\Bson\Exceptions\InvalidBsonValueException;
use Stringable;

/**
 * BSON 64-bit integer, mirroring MongoDB\BSON\Int64.
 *
 * A PHP integer is already 64-bit, so this exists for the same reason it does in
 * the driver: to keep the BSON type of a value that would otherwise be written
 * as an int32, and to carry one back unchanged.
 */
readonly class Int64 implements Type, Stringable, JsonSerializable
{
    // Public on purpose: the extension reads an object's public properties when a
    // document crosses to it and writes them in place when one comes back, so a
    // protected property would not cross. The class is readonly, so the value object
    // stays immutable regardless.
    public int $value;

    public function __construct(string|int $value)
    {
        $number = is_int($value) ? $value : IntegerParser::parse($value);

        if ($number === null) {
            throw new InvalidBsonValueException(
                message: sprintf('Error parsing "%s" as 64-bit integer for %s initialization', $value, self::class),
            );
        }

        $this->value = $number;
    }

    public function toInt(): int
    {
        return $this->value;
    }

    /** @return array<string, string> */
    public function jsonSerialize(): array
    {
        return ['$numberLong' => (string) $this->value];
    }

    public function __toString(): string
    {
        return (string) $this->value;
    }
}
