<?php

declare(strict_types=1);

namespace SConcur\Tests\Feature\Fork;

use PHPUnit\Framework\TestCase;
use SConcur\Tests\Impl\PhpScript;

class ForkGroupTest extends TestCase
{
    protected const string PRELUDE = <<<'PHP'
    require $argv[1] . '/vendor/autoload.php';

    use SConcur\ForkGroup;
    use SConcur\Features\Sleeper\Sleeper;
    use SConcur\Exceptions\Fork\ForkTaskException;
    use SConcur\Process\ProcessControl;
    use SConcur\WaitGroup;

    PHP;

    public function testClosuresCreatedAfterTheGroupAndBoundObjectsAreInherited(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $group = ForkGroup::create(maxConcurrency: 2);
            $object = new class {
                protected int $value = 42;

                public function callback(): Closure
                {
                    return fn(): int => $this->value;
                }
            };
            $captured = 7;
            $first = $group->add($object->callback());
            $second = $group->add(static function () use (&$captured): array {
                $captured = 99;

                return [$captured, getmypid()];
            });
            $values = $group->waitResults();

            echo json_encode([$values[$first], $values[$second][0], $captured,
                $values[$second][1] !== getmypid()]);
            PHP);

        self::assertSame('[42,99,7,true]', $output);
    }

    public function testChildCanDriveNestedCoroutinesAndReturnBinaryData(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $group = ForkGroup::create(maxConcurrency: 2);

            for ($index = 0; $index < 4; ++$index) {
                $group->add(static function () use ($index): array {
                    $nested = WaitGroup::create();

                    for ($timer = 0; $timer < 3; ++$timer) {
                        $nested->add(static function () use ($timer): int {
                            Sleeper::usleep(microseconds: 1000);

                            return $timer;
                        });
                    }

                    return [array_sum($nested->waitResults()), str_repeat("\x00\xff", 524288), $index];
                });
            }

            $valid = true;

            foreach ($group->iterate() as $result) {
                $valid = $valid && $result[0] === 3 && $result[1] === str_repeat("\x00\xff", 524288);
            }

            echo json_encode($valid);
            PHP);

        self::assertSame('true', $output);
    }

    public function testConcurrencyIsBoundedAndNewClosuresCanBeAddedWhileIterating(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $group = ForkGroup::create(maxConcurrency: 2);
            $callback = static function (): array {
                $start = hrtime(true);

                usleep(30000);

                return [$start, hrtime(true)];
            };

            for ($index = 0; $index < 5; ++$index) {
                $group->add($callback);
            }

            $events = [];
            $count = 0;

            foreach ($group->iterate() as [$start, $end]) {
                $events[] = [$start, 1];
                $events[] = [$end, -1];

                if (++$count === 1) {
                    $group->add(static fn(): array => $callback());
                }
            }

            sort($events);

            $active = 0;
            $peak = 0;

            foreach ($events as [$time, $change]) {
                $active += $change;
                $peak = max($peak, $active);
            }

            echo json_encode([$count, $peak, $active]);
            PHP);

        self::assertSame('[6,2,0]', $output);
    }

    public function testExceptionsExitTimeoutAndInvalidResultsCleanUpAllChildren(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $cases = [
                static function (): never { throw new DomainException('child failure'); },
                static function (): never { exit(0); },
                static function (): never { exit(23); },
                static function (): int { while (true) {} },
                static fn(): string => str_repeat('x', 20000),
                static fn(): object => new stdClass(),
                static function (): void {
                    ProcessControl::kill(pid: getmypid(), signal: SConcur\Process\ProcessSignalEnum::Kill);
                },
                static function (): array { $array = []; $array[] = &$array; return $array; },
            ];
            $before = count(ProcessControl::openDescriptors());
            $errors = [];

            foreach ($cases as $index => $callback) {
                $group = ForkGroup::create(maxConcurrency: 2, maxResultBytes: 1024);
                $group->add(static function (): void { sleep(20); });
                $key = $group->add(callback: $callback, timeoutMs: $index === 3 ? 30 : 0);
                $group->add(static function (): void { echo 'queued callback ran'; });

                try {
                    $group->waitAll();
                    $errors[] = 'missed';
                } catch (ForkTaskException $exception) {
                    $errors[] = $exception->taskKey === $key;

                    if ($index === 0) {
                        $errors[] = $exception->remoteClass === DomainException::class;
                        $errors[] = $exception->getMessage() === 'child failure';
                    }
                }
            }

            $children = trim(file_get_contents('/proc/self/task/' . getmypid() . '/children'));

            echo json_encode([!in_array(false, $errors, true) && !in_array('missed', $errors, true),
                $children, count(ProcessControl::openDescriptors()) === $before]);
            PHP);

        self::assertSame('[true,"",true]', $output);
    }

    public function testBreakingIterationAndDestructionReapChildren(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $before = count(ProcessControl::openDescriptors());

            for ($round = 0; $round < 20; ++$round) {
                $group = ForkGroup::create(maxConcurrency: 2);
                $group->add(static fn(): int => 1);
                $group->add(static function (): void { sleep(20); });

                foreach ($group->iterate() as $result) {
                    break;
                }

                unset($group);
            }

            echo json_encode([trim(file_get_contents('/proc/self/task/' . getmypid() . '/children')),
                count(ProcessControl::openDescriptors()) === $before]);
            PHP);

        self::assertSame('["",true]', $output);
    }

    public function testTaskOutputCannotCorruptItsResultOrLoseItsTail(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $group = ForkGroup::create();
            $group->add(static function (): string {
                echo str_repeat('o', 150000);
                fwrite(STDERR, str_repeat('e', 150000));

                return 'result';
            });

            echo ':' . implode('', $group->waitResults());
            PHP);

        self::assertSame(150_000, substr_count($output, 'o'));
        self::assertSame(150_001, substr_count($output, 'e'));
        self::assertStringEndsWith(':result', $output);
    }

    public function testRuntimeStartedInParentRefusesFork(): void
    {
        $output = $this->runScenario(<<<'PHP'
            Sleeper::usleep(microseconds: 1);

            try {
                ForkGroup::create();
                echo 'missed';
            } catch (SConcur\Exceptions\Process\ForkRefusedException) {
                echo 'refused';
            }
            PHP);

        self::assertSame('refused', $output);
    }

    public function testQueuedTimeoutStartsAtLaunchAndNullIsAValidResult(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $group = ForkGroup::create(maxConcurrency: 1);
            $group->add(static function (): void { usleep(60000); });
            $group->add(callback: static fn(): null => null, timeoutMs: 20);

            echo json_encode(array_values($group->waitResults()));
            PHP);

        self::assertSame('[null,null]', $output);
    }

    public function testStoppingFromAConsumerAndReentrantIterationAreSafe(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $group = ForkGroup::create();
            $group->add(static fn(): int => 1);
            $group->add(static function (): void { sleep(20); });
            $reentrantRefused = false;
            $count = 0;

            foreach ($group->iterate() as $result) {
                ++$count;

                try {
                    $group->waitAll();
                } catch (SConcur\Exceptions\Fork\ForkGroupStateException) {
                    $reentrantRefused = true;
                }

                $group->stop();
            }

            echo json_encode([$reentrantRefused, $count, $group->isStopped(),
                trim(file_get_contents('/proc/self/task/' . getmypid() . '/children'))]);
            PHP);

        self::assertSame('[true,1,true,""]', $output);
    }

    public function testParentCoroutinesCannotBeInheritedIntoTaskSchedulers(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $group = ForkGroup::create();
            $group->add(static fn(): int => 1);
            $scheduler = SConcur\Scheduler\Scheduler::get();
            $scheduler->spawn(static function () use ($scheduler): void {
                $scheduler->switch(quantumMs: 0);

                echo 'inherited callback ran';
            });

            try {
                $group->waitAll();
                echo 'missed';
            } catch (SConcur\Exceptions\Fork\ForkGroupStateException) {
                echo 'refused';
            } finally {
                $scheduler->shutdown();
            }
            PHP);

        self::assertSame('refused', $output);
    }

    public function testResultPipesDoNotLeakIntoProgramsStartedByParentOrChild(): void
    {
        $output = $this->runScenario(<<<'PHP'
            $listing = static function (): string {
                $code = '$open = []; foreach (glob("/proc/self/fd/*") as $file) '
                    . '{ if (is_link($file)) { $open[] = basename($file); } } echo implode(",", $open);';

                return shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code));
            };
            $baseline = $listing();
            $group = ForkGroup::create(maxConcurrency: 2);
            $key = $group->add($listing);
            $group->add(static function (): int { usleep(30000); return 1; });
            $values = [];
            $parentListing = null;

            foreach ($group->iterate() as $taskKey => $value) {
                $values[$taskKey] = $value;
                $parentListing ??= $listing();
            }

            echo json_encode([$values[$key] === '0,1,2', $parentListing === $baseline]);
            PHP);

        self::assertSame('[true,true]', $output);
    }

    protected function runScenario(string $code): string
    {
        return PhpScript::run(
            code: self::PRELUDE . $code,
            arguments: [PhpScript::projectRoot()],
        );
    }
}
