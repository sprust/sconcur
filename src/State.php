<?php

declare(strict_types=1);

namespace SConcur;

use Fiber;
use SConcur\Connection\Extension;
use SConcur\Flow\CurrentFlow;
use SConcur\Scheduler\Scheduler;

class State
{
    /**
     * Stand-in fiber id for the process root context — the ultimate ancestor of
     * every coroutine's context and the context used outside any fiber.
     * spl_object_id() never returns 0, so 0 can never clash with a real fiber and
     * the root is never removed by unRegisterFiber().
     */
    public const int ROOT_CONTEXT_ID = 0;

    /**
     * array<$fiberId, $flow>
     *
     * @var array<int, CurrentFlow>
     */
    protected static array $fiberFlows = [];

    /**
     * Per-coroutine context: own key-value map by monotonic context id (0 = process root).
     * Created lazily on the first write; reads walk the parent chain below.
     *
     * @var array<int, array<string, mixed>>
     */
    protected static array $fiberContext = [];

    /**
     * Context inheritance links: child context id => parent context id. Set when a
     * coroutine is spawned (Scheduler::spawn / WaitGroup::add); a coroutine
     * created outside any fiber points at ROOT_CONTEXT_ID. Because context ids are
     * monotonic and never reused, fiber recycling in FiberPool can neither cross-leak
     * context between requests nor introduce a parent cycle.
     *
     * @var array<int, int>
     */
    protected static array $fiberContextParent = [];

    /**
     * Active coroutine fiber id => monotonic context id.
     *
     * @var array<int, int>
     */
    protected static array $fiberContextId = [];

    /**
     * Reference count per non-root context id: 1 for its owning coroutine, plus 1
     * for each live child context or deferred WaitGroup entry pointing at it. When
     * this drops to 0 the node is freed and its parent's count is decremented.
     *
     * @var array<int, int>
     */
    protected static array $contextRefCount = [];

    protected static int $contextCounter = 0;

    /**
     * array<$flowKey, array<$fiberId, true>>
     *
     * @var array<string, array<int, true>>
     */
    protected static array $flowFibers = [];

    /**
     * Flows created for synchronous (non-fiber) iterable operations. Such a flow
     * lives until its cursor is exhausted or the iterator is released.
     *
     * array<$taskKey, $flowKey>
     *
     * @var array<string, string>
     */
    protected static array $syncTaskFlows = [];

    /**
     * Fiber id of a coroutine currently inside a suspend transition — between
     * announcing a suspend (registering a group waiter, entering
     * FeatureExecutor::suspend or Scheduler::switch) and the Fiber::suspend call
     * itself. Automatic preemption must not park a coroutine inside that window:
     * the interleaving desynchronizes the suspend bookkeeping (a waiter woken
     * before it suspended, a switch queue entry for a coroutine that went on to
     * await a task result). Only one coroutine runs at a time, so a single slot
     * is enough; it matters only while its owner is running, so an unconditional
     * clear after any suspend returns is safe.
     */
    protected static ?int $suspendingFiberId = null;

    public static function markSuspending(int $fiberId): void
    {
        static::$suspendingFiberId = $fiberId;
    }

    public static function clearSuspending(): void
    {
        static::$suspendingFiberId = null;
    }

    public static function isSuspending(int $fiberId): bool
    {
        return static::$suspendingFiberId === $fiberId;
    }

    public static function registerFiberFlow(int $fiberId, CurrentFlow $flow): void
    {
        static::$fiberFlows[$fiberId]             = $flow;
        static::$flowFibers[$flow->key][$fiberId] = true;
    }

    /**
     * Whether this fiber is one the library made a coroutine out of. An application's own
     * Fiber has no flow here, so a feature called on it takes the synchronous path.
     */
    public static function isAsyncFiber(int $fiberId): bool
    {
        return isset(static::$fiberFlows[$fiberId]);
    }

    public static function unRegisterFiber(int $fiberId): void
    {
        $flow = static::$fiberFlows[$fiberId] ?? null;

        if ($flow !== null) {
            unset(static::$flowFibers[$flow->key][$fiberId]);

            if ((static::$flowFibers[$flow->key] ?? []) === []) {
                unset(static::$flowFibers[$flow->key]);
            }
        }

        unset(static::$fiberFlows[$fiberId]);

        $contextId = static::$fiberContextId[$fiberId] ?? null;

        if ($contextId !== null) {
            unset(static::$fiberContextId[$fiberId]);

            static::releaseContext($contextId);
        }
    }

    /**
     * Allocates a fresh monotonic context node for a newly started coroutine and
     * links it to $parentFiberId (the parent's monotonic context id, or
     * ROOT_CONTEXT_ID outside any coroutine). Called before the fiber starts so
     * its first run already sees the inherited keys.
     */
    public static function registerCoroutineContext(int $fiberId, int $parentFiberId): void
    {
        $contextId = ++static::$contextCounter;

        static::$fiberContextId[$fiberId]       = $contextId;
        static::$contextRefCount[$contextId]    = 1;
        static::$fiberContextParent[$contextId] = $parentFiberId;

        if ($parentFiberId !== self::ROOT_CONTEXT_ID && isset(static::$contextRefCount[$parentFiberId])) {
            ++static::$contextRefCount[$parentFiberId];
        }
    }

    /**
     * Holds a reference to a parent context id across a deferred launch (queued
     * WaitGroup member), so the parent's context survives until the child starts
     * even if the parent finishes first.
     */
    public static function retainContext(int $contextId): void
    {
        if ($contextId !== self::ROOT_CONTEXT_ID && isset(static::$contextRefCount[$contextId])) {
            ++static::$contextRefCount[$contextId];
        }
    }

    /**
     * Drops one reference to a context id and frees any dead ancestor chain whose
     * reference count reaches zero.
     */
    public static function releaseContext(int $contextId): void
    {
        while ($contextId !== self::ROOT_CONTEXT_ID && isset(static::$contextRefCount[$contextId])) {
            --static::$contextRefCount[$contextId];

            if (static::$contextRefCount[$contextId] > 0) {
                break;
            }

            $parentContextId = static::$fiberContextParent[$contextId] ?? self::ROOT_CONTEXT_ID;

            unset(
                static::$contextRefCount[$contextId],
                static::$fiberContext[$contextId],
                static::$fiberContextParent[$contextId],
            );

            $contextId = $parentContextId;
        }
    }

    /**
     * Context id identifying the current coroutine's context — the monotonic id
     * bound to the running SConcur fiber, or ROOT_CONTEXT_ID outside any tracked
     * coroutine.
     */
    public static function currentContextFiberId(): int
    {
        $currentFiber = Fiber::getCurrent();

        if ($currentFiber === null) {
            return self::ROOT_CONTEXT_ID;
        }

        return static::$fiberContextId[spl_object_id($currentFiber)] ?? self::ROOT_CONTEXT_ID;
    }

    /**
     * Read-through lookup: the own map first, then up the parent chain to the
     * root. Returns null when the key is absent everywhere.
     */
    public static function contextFind(int $fiberId, string $key): mixed
    {
        $current = $fiberId;

        while (true) {
            if (array_key_exists($key, static::$fiberContext[$current] ?? [])) {
                return static::$fiberContext[$current][$key];
            }

            $parent = static::$fiberContextParent[$current] ?? null;

            if ($parent === null) {
                return null;
            }

            $current = $parent;
        }
    }

    /**
     * Whether the key is visible from this coroutine (own map or any ancestor) —
     * by key presence, so a stored null still counts as present.
     */
    public static function contextHas(int $fiberId, string $key): bool
    {
        $current = $fiberId;

        while (true) {
            if (array_key_exists($key, static::$fiberContext[$current] ?? [])) {
                return true;
            }

            $parent = static::$fiberContextParent[$current] ?? null;

            if ($parent === null) {
                return false;
            }

            $current = $parent;
        }
    }

    /**
     * Writes the key into this coroutine's own map. With $replace = false an
     * existing local key is kept; an inherited (ancestor) key is shadowed, not
     * counted as "already set" locally.
     */
    public static function contextSet(int $fiberId, string $key, mixed $value, bool $replace): void
    {
        if ($fiberId !== self::ROOT_CONTEXT_ID && !isset(static::$contextRefCount[$fiberId])) {
            return;
        }

        if (!$replace && array_key_exists($key, static::$fiberContext[$fiberId] ?? [])) {
            return;
        }

        static::$fiberContext[$fiberId][$key] = $value;
    }

    /**
     * Removes the key from this coroutine's own map only; inherited keys are left
     * intact.
     */
    public static function contextForget(int $fiberId, string $key): void
    {
        unset(static::$fiberContext[$fiberId][$key]);
    }

    public static function getCurrentFlow(): CurrentFlow
    {
        $currentFiber = Fiber::getCurrent();

        if ($currentFiber === null) {
            $isAsync = false;
            $flowKey = static::newFlowKey();
        } else {
            $fiberId = spl_object_id($currentFiber);

            unset($currentFiber);

            if (array_key_exists($fiberId, self::$fiberFlows)) {
                $isAsync = true;
                $flowKey = self::$fiberFlows[$fiberId]->key;
            } else {
                $isAsync = false;
                $flowKey = static::newFlowKey();
            }
        }

        return new CurrentFlow(
            isAsync: $isAsync,
            key: $flowKey,
        );
    }

    public static function registerSyncTaskFlow(string $taskKey, string $flowKey): void
    {
        static::$syncTaskFlows[$taskKey] = $flowKey;
    }

    public static function releaseSyncTaskFlow(string $taskKey): void
    {
        $flowKey = static::$syncTaskFlows[$taskKey] ?? null;

        if ($flowKey === null) {
            return;
        }

        unset(static::$syncTaskFlows[$taskKey]);

        Extension::get()->stopFlow($flowKey);
    }

    /**
     * @param bool $stopExtensionFlow false skips the extension-side stopFlow crossing —
     *                                for a flow that was never created there (a
     *                                spawned coroutine that only fired detached
     *                                fire-and-forget pushes)
     */
    public static function deleteFlow(string $flowKey, bool $stopExtensionFlow = true): void
    {
        if (isset(static::$flowFibers[$flowKey])) {
            foreach (static::$flowFibers[$flowKey] as $fiberId => $_) {
                static::unRegisterFiber($fiberId);
            }
        }

        if ($stopExtensionFlow) {
            Extension::get()->stopFlow($flowKey);
        }
    }

    protected static function newFlowKey(): string
    {
        return uniqid('', true);
    }
}
