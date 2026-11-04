<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Connection;

use Closure;
use SConcur\Tests\Feature\BaseTestCase;
use SConcur\Tests\Impl\BoundaryValueCorpus;
use stdClass;
use function SConcur\Extension\push;

class BoundaryReaderTest extends BaseTestCase
{
    public function testOnlyInitializedPublicPropertiesAreRead(): void
    {
        $value = new class {
            public string $uninitialized;

            public string $value = 'readable';

            protected Closure $hidden;

            public function __construct()
            {
                $this->hidden = static fn(): int => 42;
            }
        };

        // Reading the hidden Closure would refuse the payload; touching the
        // uninitialized string as a string would read an invalid zval.
        $response = push('reader', 'nope', 'reader:1', ['value' => $value], 0);

        self::assertStringContainsString('unknown method', $response);
    }

    public function testGeneratedValuesReachMethodValidationWithoutAReaderFailure(): void
    {
        foreach (BoundaryValueCorpus::cases() as $name => $value) {
            $response = push('reader', 'nope', 'reader:1', ['value' => $value], 0);

            self::assertStringContainsString('unknown method', $response, $name);
        }
    }

    public function testBinaryKeysAndStringsDoNotCrashTheReader(): void
    {
        $response = push('reader', 'nope', 'reader:1', ["\0\xffkey" => "\xff\0value"], 0);

        self::assertStringContainsString('unknown method', $response);
    }

    public function testTheDepthLimitAcceptsItsBoundaryAndRefusesTheNextLevel(): void
    {
        $value = null;

        for ($depth = 0; $depth < 256; $depth++) {
            $value = [$value];
        }

        self::assertStringContainsString('unknown method', push('reader', 'nope', 'reader:1', $value, 0));
        self::assertStringContainsString('deeper than 256', push('reader', 'nope', 'reader:1', [$value], 0));
    }

    public function testRecursiveArrayAndObjectFailWithoutOverflowingTheStack(): void
    {
        $array         = [];
        $array['self'] = &$array;

        $object       = new stdClass();
        $object->self = $object;

        foreach ([
            $array,
            $object,
        ] as $value) {
            self::assertStringContainsString(
                'deeper than 256',
                push('reader', 'nope', 'reader:1', ['value' => $value], 0),
            );
        }

        self::assertStringContainsString('unknown method', push('reader', 'nope', 'reader:1', [], 0));
    }
}
