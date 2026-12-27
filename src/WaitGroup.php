<?php

declare(strict_types=1);

namespace SConcur;

use Closure;
use Fiber;
use Generator;
use RuntimeException;
use SConcur\Exceptions\CallbackExecutionException;
use SConcur\Exceptions\CoroutineTimeoutException;
use SConcur\Exceptions\FlowStoppedException;
use SConcur\Exceptions\InvalidMaxConcurrencyException;
use SConcur\Flow\CurrentFlow;
use SConcur\Scheduler\Coroutine;
use SConcur\Scheduler\Scheduler;
use Throwable;

class WaitGroup
{
    protected static int $counter = 0;

    /**
     * Monotonic counter feeding callback keys. A callback key only has to be
     * unique among this process's live callbacks, so a never-reused counter is
     * enough — and far cheaper than uniqid() on the fan-out hot path (same
     * reasoning as Scheduler::$spawnCounter).
     */
    protected static int $callbackKeyCounter = 0;

    /**
     * Live coroutines of this group: fiber id => callback key.
     *
     * @var array<int, string>
     */
    protected array $members = [];

    /**
     * Settled coroutine results awaiting delivery through iterate():
     * callback key => return value.
     *
     * @var array<string, mixed>
     */
    protected array $ready = [];

    /**
     * Callbacks added while the group was at its concurrency limit, not launched
     * yet (no fiber, nothing sent to the extension). Drained by fillSlots() as members finish.
     * Keyed by callback key, in add() order; each entry keeps the callback and the
     * context parent to inherit at launch time.
     *
     * @var array<string, array{callback: Closure, parentContextFiberId: int, timeoutMs: int}>
     */
    protected array $pending = [];

    /**
     * First failure raised by a coroutine of this group; rethrown from iterate().
     */
    protected ?Throwable $failure = null;

    protected string $flowKey;

    protected bool $stopped = false;

    /**
     * @param int $maxConcurrency max simultaneously live (launched, unfinished) members;
     *                            0 = unlimited (default). Extra add()s queue and launch as
     *                            slots free. The limit is a resource backpressure knob
     *                            (memory, DB connection pools, in-flight extension tasks): since
     *                            boundary crossings left the fiber stacks (dispatchPendingTask) the
     *                            fan-out scales linearly and needs no cap for speed.
     */
    protected function __construct(protected int $maxConcurrency = 0)
    {
        if ($maxConcurrency < 0) {
            throw new InvalidMaxConcurrencyException(
                sprintf('WaitGroup maxConcurrency must be >= 0, got %d', $maxConcurrency),
            );
        }

        ++static::$counter;

        $this->flowKey = (string) static::$counter;
    }

    public static function create(int $maxConcurrency = 0): WaitGroup
    {
        return new WaitGroup(maxConcurrency: $maxConcurrency);
    }

    /**
     * Adds a callback to the group and answers the key its result will be yielded under.
     *
     * @param Closure(): mixed $callback
     * @param int              $timeoutMs how long the callback may run before it is unwound
     *                                    where it stands (CoroutineTimeoutException); 0, the
     *                                    default, means no deadline. Counted from the moment
     *                                    the callback starts, not from here — see launch()
     */
    public function add(Closure $callback, int $timeoutMs = 0): string
    {
        // Screened before anything is built: a refusal after the member is registered would
        // leave the group with a phantom one — live, never started, and waited for for ever.
        Scheduler::assertTimeout($timeoutMs);

        $this->stopped = false;

        $callbackKey = 'cb_' . (++static::$callbackKeyCounter);

        // Capture the context to inherit now (the coroutine adding this, or the
        // root outside any fiber), so a deferred launch still inherits the adder's
        // keys rather than whatever context the scheduler happens to run it under.
        $parentContextFiberId = State::currentContextFiberId();

        if ($this->hasFreeSlot()) {
            try {
                $this->launch(
                    callbackKey: $callbackKey,
                    callback: $callback,
                    parentContextFiberId: $parentContextFiberId,
                    timeoutMs: $timeoutMs,
                );
            } catch (CoroutineTimeoutException $exception) {
                // The member ran out of its own allowance before it ever suspended, which
                // preemption makes reachable. That is the member failing, and the failure
                // belongs to the group — fillSlots() has always routed it there, and which
                // path a member took to its slot cannot change what its timeout means.
                //
                // Letting it out here would surface in the adder's stack as if the adder's
                // own deadline had passed: its catch for that fires, and a server handler
                // that lets one through answers nothing at all, because a stop is exactly
                // what it reads as "unwound on purpose".
                $this->markFailure($exception);
            }
        } else {
            // At capacity: queue it. Nothing is created or sent to the extension until a slot
            // frees and the scheduler calls fillSlots(). The timeout travels with it
            // rather than being turned into a deadline here — a callback that waited
            // out a slot would otherwise be born already expired.
            State::retainContext($parentContextFiberId);

            $this->pending[$callbackKey] = [
                'callback'             => $callback,
                'parentContextFiberId' => $parentContextFiberId,
                'timeoutMs'            => $timeoutMs,
            ];
        }

        return $callbackKey;
    }

    /**
     * Launches the queued coroutines into the slots freed by finished members.
     * Called by the scheduler (from forget()) after a member completes or fails, so
     * the scheduler stays the single place coroutines are started and resumed.
     */
    public function fillSlots(): void
    {
        // A failed group is about to unwind through iterate()'s finally (stop());
        // do not launch anything more into it.
        if ($this->failure !== null) {
            return;
        }

        while ($this->pending !== [] && $this->hasFreeSlot()) {
            $callbackKey = array_key_first($this->pending);
            $queued      = $this->pending[$callbackKey];

            unset($this->pending[$callbackKey]);

            try {
                $this->launch(
                    callbackKey: $callbackKey,
                    callback: $queued['callback'],
                    parentContextFiberId: $queued['parentContextFiberId'],
                    timeoutMs: $queued['timeoutMs'],
                );
            } catch (CallbackExecutionException | FlowStoppedException $exception) {
                // A deferred callback threw before its first suspend: its failure
                // belongs to the group (surfaced at iterate()), not to the scheduler.
                // A deliberate unwind arrives unwrapped, as it does from anywhere else.
                $this->markFailure($exception);

                return;
            } finally {
                State::releaseContext($queued['parentContextFiberId']);
            }
        }
    }

    public function waitAll(): int
    {
        return iterator_count($this->iterate());
    }

    /**
     * @return array<string, mixed>
     */
    public function waitResults(): array
    {
        $results = [];

        foreach ($this->iterate() as $key => $result) {
            $results[$key] = $result;
        }

        return $results;
    }

    /**
     * Yields each coroutine's result as it settles. Delegates all waiting to the
     * Scheduler: at the top level it drives the scheduler loop; nested inside a
     * coroutine it cooperatively suspends so the outer flow keeps progressing.
     *
     * @return Generator<string, mixed>
     */
    public function iterate(): Generator
    {
        try {
            while (true) {
                if ($this->failure !== null) {
                    $failure       = $this->failure;
                    $this->failure = null;

                    /**
                     * Not to write Throwable in the annotation
                     *
                     * @var RuntimeException $failure
                     */

                    throw $failure;
                }

                if ($this->ready !== []) {
                    $callbackKey = array_key_first($this->ready);
                    $value       = $this->ready[$callbackKey];

                    unset($this->ready[$callbackKey]);

                    yield $callbackKey => $value;

                    continue;
                }

                if ($this->members === []) {
                    break;
                }

                if (Fiber::getCurrent() === null) {
                    Scheduler::get()->run($this);
                } else {
                    Scheduler::get()->awaitGroup($this);
                }
            }
        } finally {
            $this->stop();
        }
    }

    /**
     * Unwinds every live member with FlowStoppedException and releases the
     * group's flow. Called by iterate()'s finally, by the destructor, and
     * directly to abandon whatever work is left.
     *
     * The members are unwound here and now, and so is the extension-side flow:
     * State::deleteFlow crosses immediately, from wherever stop() was called.
     * Results of tasks that were already in flight are dropped when they arrive.
     */
    public function stop(): void
    {
        if ($this->stopped && $this->members === [] && $this->pending === []) {
            return;
        }

        $this->stopped = true;

        $members = $this->members;
        $pending = $this->pending;

        $this->members = [];
        $this->ready   = [];
        $this->pending = [];
        $this->failure = null;

        foreach ($pending as $queued) {
            State::releaseContext($queued['parentContextFiberId']);
        }

        Scheduler::get()->clearGroupWaiter($this->flowKey);

        // Unwind still-suspended coroutines so their finally-blocks and local
        // destructors run (rollback a transaction, release a lock, ...). Done
        // before deleteFlow() so finally-blocks doing synchronous cleanup still
        // resolve the flow; cleanup that itself suspends on a new async call is
        // best-effort.
        foreach ($members as $fiberId => $callbackKey) {
            $coroutine = Scheduler::get()->detach($fiberId);

            if ($coroutine === null || !$coroutine->fiber->isSuspended()) {
                continue;
            }

            try {
                $coroutine->fiber->throw(new FlowStoppedException(message: 'Flow stopped'));
            } catch (Throwable) {
                // The unwinding callback may surface an exception; it must not
                // prevent stopping the remaining coroutines or the flow.
            } finally {
                State::clearSuspending();
            }
        }

        State::deleteFlow($this->flowKey);
    }

    /**
     * Group key as seen by the Scheduler (== flow key).
     */
    public function key(): string
    {
        return $this->flowKey;
    }

    public function isLive(): bool
    {
        return $this->members !== [];
    }

    public function hasReadyOrFailure(): bool
    {
        return $this->ready !== [] || $this->failure !== null;
    }

    public function markReady(string $callbackKey, mixed $value): void
    {
        $this->ready[$callbackKey] = $value;
    }

    public function markFailure(Throwable $exception): void
    {
        $this->failure ??= $exception;
    }

    public function removeMember(int $fiberId): void
    {
        unset($this->members[$fiberId]);
    }

    /**
     * Whether another member may be launched right now. maxConcurrency 0 = unlimited.
     */
    protected function hasFreeSlot(): bool
    {
        return $this->maxConcurrency === 0 || count($this->members) < $this->maxConcurrency;
    }

    /**
     * Creates the fiber, registers it in State/Scheduler and runs it up to its first
     * suspend. Shared by the immediate add() path and the deferred fillSlots() path.
     *
     * A callback that throws before suspending leaves here as a CallbackExecutionException,
     * which add() lets propagate and fillSlots() turns into a group failure. A deliberate
     * unwind travels unwrapped instead — the way it does from everywhere else it can
     * surface — and both callers route a member's own timeout to the group, so the same
     * event does not mean two different things depending on whether a slot was free.
     *
     * @param Closure(): mixed $callback
     */
    protected function launch(
        string $callbackKey,
        Closure $callback,
        int $parentContextFiberId,
        int $timeoutMs = 0,
    ): void {
        $fiber   = new Fiber($callback);
        $fiberId = spl_object_id($fiber);

        State::registerFiberFlow(
            fiberId: $fiberId,
            flow: new CurrentFlow(
                isAsync: true,
                key: $this->flowKey,
            ),
        );

        // Recorded before start() so the child's first run already sees the
        // inherited keys.
        State::registerCoroutineContext(
            fiberId: $fiberId,
            parentFiberId: $parentContextFiberId,
        );

        $this->members[$fiberId] = $callbackKey;

        $coroutine = new Coroutine(
            id: $fiberId,
            fiber: $fiber,
            group: $this,
            callbackKey: $callbackKey,
        );

        Scheduler::get()->register($coroutine);

        // Counted from here and not from add(): this is the moment the callback
        // starts running, and a callback that waited for a free slot gets its whole
        // allowance rather than what was left of it.
        if ($timeoutMs > 0) {
            Scheduler::get()->setDeadline(
                coroutine: $coroutine,
                timeoutMs: $timeoutMs,
            );
        }

        try {
            // First run up to the first suspend. May happen nested inside another
            // coroutine; that is fine — it ends at a suspend that returns here.
            // An async call suspends with a pending task instead of pushing to the extension
            // from the fiber stack; the push is performed here, on the adder's
            // stack (the root at the top level).
            $suspendValue = $fiber->start();

            Scheduler::get()->dispatchPendingTask(
                fiber: $fiber,
                fiberId: $fiberId,
                suspendValue: $suspendValue,
            );
        } catch (FlowStoppedException $exception) {
            // A deliberate unwind — the callback ran past its deadline before it ever
            // suspended, or the group was stopped under it. It travels as it is, the way
            // it does from every other place it can surface (Scheduler::failCoroutine,
            // FeatureExecutor::suspend), so a catch written for one covers the other.
            $this->discard($fiberId);

            throw $exception;
        } catch (Throwable $exception) {
            $this->discard($fiberId);

            throw new CallbackExecutionException(
                message: $exception->getMessage(),
                previous: $exception,
            );
        }

        // Synchronous callback (no async call): its result is ready immediately.
        if ($fiber->isTerminated()) {
            $this->ready[$callbackKey] = $fiber->getReturn();

            $this->discard($fiberId);
        }
    }

    private function discard(int $fiberId): void
    {
        Scheduler::get()->detach($fiberId);
        State::unRegisterFiber($fiberId);

        unset($this->members[$fiberId]);
    }

    public function __destruct()
    {
        if ($this->stopped && $this->members === [] && $this->pending === []) {
            return;
        }

        try {
            $this->stop();
        } catch (Throwable) {
            // Destructor safety net: do not throw (e.g. if the extension is not loaded).
        }
    }
}
