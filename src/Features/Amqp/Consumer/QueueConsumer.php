<?php

declare(strict_types=1);

namespace SConcur\Features\Amqp\Consumer;

use Closure;
use SConcur\Connection\Extension;
use SConcur\Deadline;
use SConcur\Exceptions\Amqp\ChannelException;
use SConcur\Exceptions\Amqp\ChannelLoanException;
use SConcur\Exceptions\Amqp\ConnectionException;
use SConcur\Exceptions\Amqp\QueueException;
use SConcur\Exceptions\CoroutineTimeoutException;
use SConcur\Exceptions\FlowStoppedException;
use SConcur\Exceptions\TaskErrorException;
use SConcur\Features\Amqp\AmqpCommandEnum;
use SConcur\Features\Amqp\Channel;
use SConcur\Features\Amqp\Connection;
use SConcur\Features\Amqp\Delivery;
use SConcur\Features\Amqp\Payloads\AmqpPayload;
use SConcur\Features\Amqp\Support\AmqpFailure;
use SConcur\Features\Amqp\Support\DeliveryCodec;
use SConcur\Features\Server\ServerRuntimeSupportTrait;
use SConcur\Features\Server\StopRequest;
use SConcur\Scheduler\Scheduler;
use Throwable;
use WeakReference;

/**
 * A long-lived worker pulling several queues at once. It is a server in everything but the
 * socket: the extension side opens the consumers and publishes every delivery of all of them as
 * one stream, `Scheduler::serve()` drives that stream, and each message is handled in a
 * coroutine of its own — the same loop, the same graceful shutdown and the same automatic
 * preemption, off unless asked for, the HTTP, socket and WebSocket servers run on.
 *
 * The channels behind the consumers belong to the extension side. That is what keeps this class
 * free of questions about the runtime: a stop cancels the consumers and leaves the channels
 * open so the acknowledgements in flight still land, and the flow ending closes them.
 *
 * Those channels are never handed to a handler. A prefetch above one puts several messages
 * of one consumer in flight at once, each in a handler of its own, so the channel they
 * arrived on belongs to none of them — and publisher confirms are channel-wide. A handler
 * that publishes is lent a channel nobody else holds (PublishChannelPool); what it does
 * there cannot reach its neighbours, whatever the prefetch.
 *
 * Built to be supervised: a WorkerMaster group's role builds and runs it, and the run ends on
 * SIGTERM, on a life limit or on losing the master. The constructor takes scalars, so
 * fromArgs() can fill them from argv for a script that runs one on its own.
 *
 * It declares nothing. Topology belongs to whoever owns it, and a consumer that redeclared a
 * queue with the wrong flags would take the channel down with a 406.
 */
class QueueConsumer
{
    use ServerRuntimeSupportTrait;

    /** How far down a `previous` chain a failure is read; deep enough for the runtime's wrappers. */
    protected const int MAX_CAUSE_DEPTH = 8;

    /** How long a consumer the broker took away waits before its queue is opened again. */
    protected const int REOPEN_INTERVAL_MS = 1_000;

    /** @var list<QueueSpec>|null parsed once, by queueSpecs() */
    protected ?array $specs = null;

    /**
     * The flow the delivery stream runs under, for as long as a run lasts. It is what a
     * message about one of this worker's consumers is addressed to — a stop, and the
     * reopening a lost acknowledgement asks for.
     */
    protected string $flowKey = '';

    /**
     * The handles over the channels the delivery stream opened, by their extension-side id. A
     * message is settled on the channel it arrived on, and this is how the runtime reaches
     * it — a handler never sees these, see the class docblock.
     *
     * Held for the run rather than per message: one channel serves many deliveries.
     *
     * @var array<string, Channel>
     */
    protected array $channels = [];

    /**
     * Which deliveries of each channel are still in a handler: the channel's id, then the
     * delivery tags being worked on. A handle is only ever let go of when its set is empty —
     * a Delivery holds its channel weakly, so dropping one out from under a running handler
     * would leave it with nothing to settle on.
     *
     * A set of tags and not a count, because a count would be wrong. Automatic preemption
     * switches coroutines between opcodes, so the read and the write of `$count + 1` can be
     * split between two handlers and one of the two increments lost — and a count that
     * reaches zero early is exactly the handle pulled out from under a running handler.
     * Writing and clearing a key of one's own has nothing to lose.
     *
     * @var array<string, array<int, true>>
     */
    protected array $inFlight = [];

    /**
     * Every limit takes 0 to mean "no limit"; the full table is in docs/amqp.md.
     *
     * @param string $queues              the queue list as JSON, see QueueSpecParser
     * @param int    $prefetchCount       unacknowledged messages one consumer may hold,
     *                                    unless its queue names its own. It is also what
     *                                    bounds how many handlers run at once: a message
     *                                    stays unacknowledged for as long as its handler
     *                                    runs
     * @param int    $handlerTimeoutMs    how long one message may spend in the handler. Past
     *                                    it the handler is unwound and its message refused
     *                                    like any other failure; the worker carries on
     * @param bool   $requeueOnFailure    where a message whose handler threw goes: false
     *                                    dead-letters it, or drops it where the queue names
     *                                    no exchange; true puts it back, which loops forever
     *                                    on a message that always fails
     * @param int    $maxMessages         drain and stop after this many. Under a worker
     *                                    master each worker stops at a number drawn
     *                                    between it and half again as many, so a pool does
     *                                    not restart as one (Scheduler::spreadLimit(),
     *                                    docs/worker-master.md)
     * @param int    $maxRuntimeSeconds   drain and stop after this long
     * @param int    $maxMemoryBytes      drain and stop once the PHP heap passes this
     * @param int    $preemptionQuantumMs what lets $handlerTimeoutMs and a stop reach a
     *                                    handler busy with computation — and keeps such a
     *                                    handler from holding off the serve loop. Off by
     *                                    default (0): with it on, the json_last_error()/
     *                                    error_get_last()/ob_* kind of process-wide state
     *                                    stops being the handler's own (see
     *                                    docs/coroutine-switching.md)
     * @param ?int   $masterPid           when set, the worker drains as soon as it is
     *                                    orphaned; null is the master that forked this
     *                                    worker (WorkerContext), or none outside a master
     */
    public function __construct(
        protected string $queues = '',
        protected int $prefetchCount = 1,
        protected int $handlerTimeoutMs = 0,
        protected bool $requeueOnFailure = false,
        protected int $maxMessages = 0,
        protected int $maxRuntimeSeconds = 0,
        protected int $maxMemoryBytes = 0,
        protected int $preemptionQuantumMs = 0,
        protected ?int $masterPid = null,
    ) {
    }

    /**
     * The queues this consumer will pull, parsed and validated — which is what the role (or
     * a script running the consumer on its own) declares before handing over, since the
     * runtime declares nothing.
     *
     * @return list<QueueSpec>
     */
    public function queueSpecs(): array
    {
        return $this->specs ??= QueueSpecParser::parse($this->queues);
    }

    /**
     * Builds a consumer from argv (`--queues=…`, `--prefetchCount=…`, `--masterPid=…`), for
     * a script that runs one on its own.
     *
     * @param array<int, string> $argv
     */
    public static function fromArgs(array $argv): self
    {
        return new self(...self::parseArgs($argv));
    }

    /**
     * Consumes until a stop is asked for, and answers how many messages were handled.
     *
     * The runtime settles the message, not the handler: returning acknowledges it, throwing
     * refuses it according to $requeueOnFailure. A handler that settled the delivery itself
     * is left alone, because a Delivery refuses to be settled twice — so a failed handler
     * costs one message rather than the worker.
     *
     * A stop finishes the message in hand: the consumers are cancelled first, and the loop
     * leaves only once the last handler has returned. There is no drain deadline of its own
     * — a handler that never ends is what the master's shutdownTimeoutMs is for, exactly as
     * with the servers.
     *
     * @param Closure(Delivery): void                 $handler
     * @param null|Closure(Throwable, Delivery): void $onError called when a handler throws;
     *                                                         without one it is logged
     */
    public function consume(Connection $connection, Closure $handler, null|Closure $onError = null): int
    {
        $specs = $this->queueSpecs();

        if (!$connection->isOpen()) {
            $connection->connect();
        }

        // Watched before the stream opens, so a signal arriving during startup is not the
        // one that gets lost.
        $stopRequest = StopRequest::watch($this->masterPid);

        $flowKey   = uniqid('amqp_', more_entropy: true);
        $startedAt = microtime(true);
        $handled   = 0;

        $this->flowKey = $flowKey;

        // Opened here rather than lazily inside the handler path, so its whole lifetime is
        // this run: a handler asks it for a channel, and the finally below gives back
        // everything it opened, however the run ends.
        $publishChannels = new PublishChannelPool(
            options: $connection->options,
            log: static function (string $message): void {
                static::logServerEvent($message);
            },
        );

        try {
            $runningTask = Extension::get()->push(
                flowKey: $flowKey,
                payload: new AmqpPayload(
                    command: AmqpCommandEnum::ConsumeServe,
                    data: [
                        'cid' => $connection->connectionId(),
                        'qs'  => static::queuesPayload($specs),
                        'ct'  => $this->prefetchCount,
                        'aa'  => false,
                        'rd'  => self::REOPEN_INTERVAL_MS,
                        'to'  => $connection->rpcTimeoutMs(),
                    ],
                ),
            );

            static::logServerEvent(sprintf(
                'sconcur amqp consumer started pid=%d version=%s queues=%d consumers=%d'
                . ' prefetchCount=%d maxMessages=%d',
                getmypid(),
                Extension::REQUIRED_EXTENSION_VERSION,
                count($specs),
                QueueSpecParser::channelCount($specs),
                $this->prefetchCount,
                $this->maxMessages,
            ));

            // The stream's own failure carries the scope the extension side put on it and reaches
            // here as the generic task failure every feature gets. Left that way, a worker
            // whose broker went down would report a task error instead of a
            // ConnectionException, and nothing catching AmqpException would see it.
            //
            // The deadline of a handler is deliberately not serve()'s own: that one unwinds
            // the whole coroutine, and a message whose coroutine the runtime has let go of
            // can no longer be refused. It is put around the handler instead, in
            // runHandler().
            try {
                Scheduler::get()->serve(
                    serverFlowKey: $flowKey,
                    serverTaskKey: $runningTask->key,
                    maxRequests: $this->maxMessages,
                    onRequest: function (array $payload) use (
                        $connection,
                        $publishChannels,
                        $handler,
                        $onError,
                        &$handled,
                    ): void {
                        $this->handleDelivery(
                            connection: $connection,
                            publishChannels: $publishChannels,
                            payload: $payload,
                            handler: $handler,
                            onError: $onError,
                            handled: $handled,
                        );
                    },
                    shouldStop: static function () use ($stopRequest): bool {
                        return $stopRequest->isRequested();
                    },
                    onDrainStart: static function () use ($flowKey): void {
                        // Cancel the consumers and keep their channels: the handlers still
                        // running answer the broker on them, and a message finished with its
                        // acknowledgement cut would go back to the queue for another worker.
                        Extension::get()->amqpStopConsuming($flowKey);
                    },
                    onShutdownStep: static function (string $step): void {
                        static::logServerEvent('sconcur amqp consumer shutdown: ' . $step);
                    },
                    preemptionQuantumMs: $this->preemptionQuantumMs,
                    handlerTimeoutMs: 0,
                    limitReached: function () use ($startedAt): ?string {
                        return $this->limitReached($startedAt);
                    },
                );
            } catch (TaskErrorException $exception) {
                throw AmqpFailure::translate(
                    exception: $exception,
                    exceptionClass: QueueException::class,
                );
            }
        } finally {
            $stopRequest->release();

            $publishChannels->close();

            $this->flowKey  = '';
            $this->channels = [];
            $this->inFlight = [];
        }

        return $handled;
    }

    /**
     * Takes one delivery through its handler, in a coroutine of its own, and lends that
     * handler a channel for as long as it runs.
     *
     * The handler never learns about the drain, so the same one works supervised and
     * standalone.
     *
     * @param array<string, mixed>                    $payload the delivery event the core built
     * @param Closure(Delivery): void                 $handler
     * @param null|Closure(Throwable, Delivery): void $onError
     */
    protected function handleDelivery(
        Connection $connection,
        PublishChannelPool $publishChannels,
        array $payload,
        Closure $handler,
        null|Closure $onError,
        int &$handled,
    ): void {
        $event = $payload;

        $channelId = isset($event['chid']) ? (string) $event['chid'] : '';

        // Held in a variable of its own for the whole of this method, and that is the
        // point of it. The registry is the only other strong reference, and
        // forgetIdleChannels() empties it of everything with no in-flight mark — which
        // this delivery does not have yet. Automatic preemption switches coroutines
        // between opcodes, so a delivery arriving on another queue can sweep in the gap
        // between the two statements below, and the handle would go with a handler about
        // to start on it. This variable dies with the method, which is exactly as long as
        // the handler and its acknowledgement take.
        $channel = $this->channelFor(
            connection: $connection,
            channelId: $channelId,
        );

        $delivery = DeliveryCodec::delivery(
            delivery: $event,
            channel: WeakReference::create($channel),
            autoAck: false,
            // Asked for at most once, and only by a handler that publishes: a worker whose
            // handlers only read opens no channel of its own at all.
            lend: static fn(): Channel => $publishChannels->lease(),
        );

        // Recorded around the handler, so the handle over this channel outlives every
        // delivery of it that is still being worked on.
        $this->inFlight[$channelId][$delivery->deliveryTag] = true;

        try {
            $this->runAndSettle(
                delivery: $delivery,
                channelId: $channelId,
                handler: $handler,
                onError: $onError,
                handled: $handled,
            );
        } finally {
            unset($this->inFlight[$channelId][$delivery->deliveryTag]);

            if (($this->inFlight[$channelId] ?? []) === []) {
                unset($this->inFlight[$channelId]);
            }

            // The loan ends with the handler, whichever way the handler ended — the next
            // message is lent this channel, and a delivery an application kept beyond its
            // handler stops answering with it.
            $lentChannel = $delivery->releaseChannel();

            if ($lentChannel !== null) {
                $publishChannels->release($lentChannel);
            }
        }
    }

    /**
     * Runs the handler for one delivery, reports what it threw, and answers the broker for a
     * message it left open.
     *
     * @param string                                  $channelId the channel the delivery arrived
     *                                                           on, so a lost acknowledgement can
     *                                                           name the consumer to reopen
     * @param Closure(Delivery): void                 $handler
     * @param null|Closure(Throwable, Delivery): void $onError
     */
    protected function runAndSettle(
        Delivery $delivery,
        string $channelId,
        Closure $handler,
        null|Closure $onError,
        int &$handled,
    ): void {
        $failed  = false;
        $requeue = $this->requeueOnFailure;

        try {
            $this->runHandler(
                handler: $handler,
                delivery: $delivery,
            );
        } catch (CoroutineTimeoutException $exception) {
            // Listed before FlowStoppedException, which it extends: the job ran past its
            // deadline, so it failed and its message is refused like any other failure.
            $failed = true;

            $this->reportFailure(
                exception: $exception,
                delivery: $delivery,
                onError: $onError,
            );
        } catch (FlowStoppedException) {
            // The runtime ended this message rather than the handler — shutdown reached a
            // coroutine mid-job. Nothing was decided about the message, so it is left
            // unsettled: that is what returns it to the broker, exactly once, when the
            // channel closes. Refusing it here would report a failure that never happened.
            return;
        } catch (Throwable $exception) {
            $failed = true;

            // A message the broker never judged goes back whatever the failure policy says:
            // that policy is for jobs that failed, and this one was not looked at.
            //
            // Once, though, and no more, which is what makes the guess above affordable. The
            // broker marks a message it hands out again, so a second failure that still
            // cannot be judged falls back to the policy: a channel dying over and over for
            // the same reason — a handler publishing to an exchange that is not there —
            // would otherwise take its message round for ever, and a worker spinning
            // silently is worse than one refusing a message the way its configuration says
            // to. A transport that really has gone is back by the second attempt.
            $requeue = $requeue
                || (!$delivery->redelivered && static::leavesMessageUnjudged($exception));

            $this->reportFailure(
                exception: $exception,
                delivery: $delivery,
                onError: $onError,
            );
        }

        $this->settle(
            delivery: $delivery,
            channelId: $channelId,
            failed: $failed,
            requeue: $requeue,
        );

        ++$handled;
    }

    /**
     * The handle over the channel a delivery arrived on. The channel itself belongs to the
     * delivery stream; this is the object the runtime settles the message through.
     *
     * A consumer the broker takes away is reopened on the extension side on a channel of its own,
     * with an id of its own, so the handle over the channel it left behind is never named
     * again. The handles of channels that have closed are let go on the way to opening a
     * new one — without that, a worker beside a broker that restarts nightly would hold
     * every dead channel it ever consumed on for as long as it lived.
     */
    protected function channelFor(Connection $connection, string $channelId): Channel
    {
        $channel = $this->channels[$channelId] ?? null;

        if ($channel !== null) {
            return $channel;
        }

        // A miss means a channel this worker has not seen before, which is one consumer
        // reopened — rare enough that the sweep below costs nothing per message.
        $this->forgetIdleChannels();

        return $this->channels[$channelId] = Channel::borrowed(
            connection: $connection,
            channelId: $channelId,
        );
    }

    /**
     * Lets go of the handles nothing is settling on right now.
     *
     * The ones still in use are kept whatever their id; the rest are rebuilt on their next
     * delivery, which costs one small object. Without this the handle over every channel a
     * lost consumer ever left behind would be held for the life of the worker.
     */
    protected function forgetIdleChannels(): void
    {
        foreach (array_keys($this->channels) as $channelId) {
            if (($this->inFlight[$channelId] ?? []) === []) {
                unset($this->channels[$channelId]);
            }
        }
    }

    /**
     * Runs the handler, under a deadline when the worker was given one.
     *
     * The deadline is the coroutine's, so it reaches the handler wherever it waits — and,
     * with preemption armed, code that never waits. What it cannot reach is a call already
     * inside the extension (docs/coroutine-timeout.md).
     *
     * @param Closure(Delivery): void $handler
     */
    protected function runHandler(Closure $handler, Delivery $delivery): void
    {
        if ($this->handlerTimeoutMs <= 0) {
            $handler($delivery);

            return;
        }

        Deadline::run(
            timeoutMs: $this->handlerTimeoutMs,
            callback: static function () use ($handler, $delivery): void {
                $handler($delivery);
            },
        );
    }

    /**
     * Whether a failed handler leaves its message unjudged, in which case putting it back is
     * not retrying a verdict but giving it a chance to be looked at at all.
     *
     * Three failures say so. The runtime could not lend the handler a channel, so the job
     * never began; the connection went away mid-command, so whatever the broker had to say
     * never arrived; or the channel was already gone when the command was tried, which is
     * reported with no reply code at all because nothing was sent and nobody answered.
     *
     * That third one is a guess and is known to be one. A channel dies from its connection
     * going away and from what was asked of it alike — a 404 to an exchange that is not
     * there kills the channel, and every later command on it reports the same codeless
     * "No channel available" — and this side cannot tell those apart at the moment it has
     * to decide. What makes the guess safe to make is that it is only taken on a message the
     * broker has not handed out before, so being wrong costs one redelivery and never a
     * loop; see where this is called.
     *
     * The chain is walked, not just the top: the runtime wraps what a coroutine throws, so a
     * handler that batches its publishes in a WaitGroup — which is what Channel::publish()
     * documents — has its failure delivered as a CallbackExecutionException with the real
     * one underneath.
     */
    protected static function leavesMessageUnjudged(Throwable $exception): bool
    {
        $cause = $exception;

        for ($depth = 0; $cause !== null && $depth < self::MAX_CAUSE_DEPTH; ++$depth) {
            if ($cause instanceof ChannelLoanException || $cause instanceof ConnectionException) {
                return true;
            }

            if ($cause instanceof ChannelException && $cause->getCode() === 0) {
                return true;
            }

            $cause = $cause->getPrevious();
        }

        return false;
    }

    /**
     * @param null|Closure(Throwable, Delivery): void $onError
     */
    protected function reportFailure(Throwable $exception, Delivery $delivery, null|Closure $onError): void
    {
        if ($onError !== null) {
            try {
                $onError($exception, $delivery);
            } catch (FlowStoppedException $stopped) {
                throw $stopped;
            } catch (Throwable $hookException) {
                static::logServerEvent(sprintf(
                    'consumer: onError hook failed on %s: %s: %s',
                    $delivery->routingKey,
                    $hookException::class,
                    $hookException->getMessage(),
                ));
            }

            return;
        }

        static::logServerEvent(sprintf(
            'consumer: handler failed on %s: %s: %s',
            $delivery->routingKey,
            $exception::class,
            $exception->getMessage(),
        ));
    }

    /**
     * Answers the broker for a delivery the handler left open; one it settled itself is left
     * alone, which is what lets the runtime take the acknowledgement over at all.
     *
     * A failed settle is logged rather than thrown: the message is the broker's problem
     * again either way, and letting it escape would end the coroutine over a dead channel.
     * It is not only logged, though — the consumer that delivered it is reopened, see
     * reopenConsumer().
     *
     * @param string $channelId the channel the delivery arrived on
     * @param bool   $requeue   where a refused message goes. Normally the worker's
     *                          `requeueOnFailure`, and always true for a message whose
     *                          handler was never given a channel to start on
     */
    protected function settle(Delivery $delivery, string $channelId, bool $failed, bool $requeue): void
    {
        if ($delivery->isSettled()) {
            return;
        }

        try {
            if ($failed) {
                $delivery->nack(requeue: $requeue);

                return;
            }

            $delivery->ack();
        } catch (FlowStoppedException $exception) {
            // A deliberate unwind mid-settle; it must not be swallowed.
            throw $exception;
        } catch (Throwable $exception) {
            static::logServerEvent(sprintf(
                'consumer: could not settle delivery %d: %s: %s',
                $delivery->deliveryTag,
                $exception::class,
                $exception->getMessage(),
            ));

            $this->reopenConsumer($channelId);
        }
    }

    /**
     * Asks the delivery stream to open the consumer of one channel again.
     *
     * A delivery that could not be settled is still owed to the broker, and the broker has
     * heard nothing about it: it goes on counting the message against that consumer's
     * prefetch and sends it nothing further, which at a prefetch of one is the queue
     * standing still until the broker's own consumer timeout — half an hour, by default,
     * of a worker at rest with a full queue in front of it. This side is the only one that
     * knows, and this is how it says so. The channel is given up, the message goes back
     * for another attempt, and a fresh consumer takes the queue a second later — the same
     * recovery a consumer the broker takes away already gets.
     *
     * Asked for whatever the settle failed with, not only for a channel that had gone.
     * Every one of them leaves the message owed, so every one of them costs the same
     * wait; being wrong costs a second of that queue and one redelivery, and the log line
     * above says which failure it was.
     */
    protected function reopenConsumer(string $channelId): void
    {
        // Nothing to name: a delivery that carried no channel id, or a settle running
        // after the run has already let go of its flow.
        if ($this->flowKey === '' || $channelId === '') {
            return;
        }

        Extension::get()->amqpReopenConsumer(
            flowKey: $this->flowKey,
            channelId: $channelId,
        );
    }

    /**
     * The life limit that says this worker has done its shift, as the shutdown line names
     * it, or null. A stop at one is a stop at a limit like maxMessages, so a master
     * replaces the worker even under OnFailure.
     */
    protected function limitReached(float $startedAt): ?string
    {
        if ($this->maxRuntimeSeconds > 0 && (microtime(true) - $startedAt) >= $this->maxRuntimeSeconds) {
            return sprintf('maxRuntimeSeconds=%d', $this->maxRuntimeSeconds);
        }

        if ($this->maxMemoryBytes > 0 && memory_get_usage() >= $this->maxMemoryBytes) {
            return sprintf('maxMemoryBytes=%d', $this->maxMemoryBytes);
        }

        return null;
    }

    /**
     * The queue list as the extension side takes it: a queue's weight is how many consumers it
     * gets, each on a channel of its own.
     *
     * @param list<QueueSpec> $specs
     *
     * @return list<array<string, mixed>>
     */
    protected static function queuesPayload(array $specs): array
    {
        $queues = [];

        foreach ($specs as $spec) {
            $queues[] = [
                'na' => $spec->name,
                'cn' => $spec->coroutineCount,
                'ct' => $spec->prefetchCount ?? 0,
            ];
        }

        return $queues;
    }
}
