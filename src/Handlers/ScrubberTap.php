<?php

namespace YorCreative\Scrubber\Handlers;

use LogicException;
use Monolog\Handler\BufferHandler;
use Monolog\Handler\FilterHandler;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Handler\GroupHandler;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\HandlerWrapper;
use Monolog\Handler\NoopHandler;
use Monolog\Handler\NullHandler;
use Monolog\Handler\OverflowHandler;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Handler\SamplingHandler;
use WeakMap;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Services\ScrubberService;

/**
 * Laravel logging tap that scrubs every record a channel's handlers write,
 * after every processor that could still add data to it.
 *
 * Supported wrapper boundary
 * --------------------------
 * The tap walks into these Monolog wrappers, and their subclasses, scrubbing
 * at each processable handler in the chain:
 *
 * - GroupHandler, and through it WhatFailureGroupHandler (a Laravel stack's
 *   ignore_exceptions) and FallbackGroupHandler;
 * - FingersCrossedHandler (Laravel's action_level), BufferHandler,
 *   SamplingHandler, FilterHandler, OverflowHandler;
 * - HandlerWrapper, which forwards its processor stack to the handler it
 *   wraps; the scrubber goes on that handler.
 *
 * A factory closure given to FingersCrossedHandler, SamplingHandler or
 * FilterHandler is replaced by one that taps the handler it builds.
 *
 * On each handler found:
 *
 * - A ProcessableHandlerInterface stack that reports itself empty (by
 *   popProcessor() throwing a LogicException) within MAX_PROCESSORS pops and
 *   then accepts pushProcessor() gets the scrubber after its own processors,
 *   which keep their order.
 * - A stack that empties but refuses pushProcessor() has its processors taken
 *   off and run, in their order, in a ProcessingWrapper in front of it,
 *   followed by the scrubber.
 * - A stack that takes the scrubber but will not take back one of its own
 *   processors keeps the scrubber and the processors after that one; that one
 *   and those before it run, in their order, in a ProcessingWrapper in front.
 * - A ProcessingWrapper running processors taken off a handler passes on, and
 *   processes, only the records that handler handles, as its stack would.
 * - A handler with no processor stack is put behind a ProcessingWrapper when
 *   nothing ahead of it scrubs: at the top of a channel, or under a
 *   HandlerWrapper at the top. Nested in a wrapper that scrubs, it is left
 *   alone.
 * - NullHandler and NoopHandler are left alone.
 *
 * Not supported -- records still arrive scrubbed of everything present when
 * they reach the handler, but data added after that can reach the sink:
 *
 * - a stack that never reports itself empty, or holds more than
 *   MAX_PROCESSORS processors: its processors are put back, and the scrubber
 *   runs in a ProcessingWrapper in front of it, before them;
 * - a wrapper not listed above (a custom one, or a HandlerWrapper subclass
 *   adding data in handle()): the tap does not see inside it, so it is
 *   scrubbed on its own stack, ahead of whatever it wraps;
 * - data a handler adds in handle() or write() itself, outside its processors,
 *   or in its formatter;
 * - processors or handlers added to a channel after the tap has run, by a tap
 *   listed after ScrubberTap that replaces handlers, say.
 *
 * On a Monolog logger, installing never throws: a refusal ends in a wrapper,
 * so Laravel never switches the channel to its emergency logger, which writes
 * unscrubbed. A "custom" channel whose logger isn't Monolog can't be tapped.
 */
class ScrubberTap
{
    /**
     * Monolog wrappers, and the property -- declared on that class -- holding
     * what they wrap: a handler, a list of handlers, or a factory not yet called.
     */
    private const WRAPPERS = [
        GroupHandler::class => 'handlers',
        FingersCrossedHandler::class => 'handler',
        BufferHandler::class => 'handler',
        SamplingHandler::class => 'handler',
        FilterHandler::class => 'handler',
        OverflowHandler::class => 'handler',
        HandlerWrapper::class => 'handler',
    ];

    /** The scrubber runs after every processor on the handler. */
    private const COVERED = 1;

    /** No processor stack: nothing on it adds data, and nothing scrubs there. */
    private const NO_STACK = 2;

    /** A processor stack that would not take the scrubber after its processors. */
    private const REFUSED = 3;

    /**
     * Handlers that already carry the scrubber. A handler shared by several
     * tapped channels -- a stack channel reuses its channels' handlers -- is
     * scrubbed once, not once per channel.
     *
     * @var WeakMap<HandlerInterface, true>|null
     */
    private static ?WeakMap $tapped = null;

    /**
     * Processor stacks that refused the scrubber, or would not take back some
     * of their own processors, with the processors taken off them to run in a
     * wrapper ahead of them. Every wrapper put in front of such a handler, by
     * any channel sharing it, runs them.
     *
     * Both maps hold state about handler objects, so they live as long as
     * those do -- in Laravel's cached channels, across requests and jobs --
     * and not in the request- or job-scoped ScrubberState: forgetting them
     * when a scope ends would scrub a shared handler twice, or lose the
     * processors taken off it, when a later channel reuses it.
     *
     * @var WeakMap<ProcessableHandlerInterface, list<callable>>|null
     */
    private static ?WeakMap $refused = null;

    /**
     * More processors than any real handler carries. A stack holding this many
     * takes the scrubber; one still not empty after one more pop never reports
     * itself empty, and is treated as refusing rather than looped on forever.
     */
    private const MAX_PROCESSORS = 256;

    public function __invoke($logger)
    {
        $logger->setHandlers(array_map(fn ($handler) => $this->tapped($handler), $logger->getHandlers()));
    }

    /**
     * $handler with the scrubber at every processable handler in its chain.
     */
    private function tapped(HandlerInterface $handler): HandlerInterface
    {
        if ($this->discardsRecords($handler) || $this->tapChain($handler) === self::COVERED) {
            return $handler;
        }

        // No processor stack to join, or one that refused the scrubber. Put
        // the handler behind one that takes it rather than let it write
        // records unscrubbed -- or throw, which sends Laravel to its
        // emergency logger, unscrubbed too.
        return $this->wrap($handler);
    }

    /**
     * Scrub at every processable handler in the chain, the top-level one and
     * each one it wraps. A wrapped handler that refuses the scrubber is
     * replaced, inside its wrapper, by one that takes it.
     *
     * Some handlers send batches without running processors, so buffering
     * wrappers must scrub records before forwarding a batch.
     *
     * @return int COVERED, NO_STACK or REFUSED, for $handler itself
     */
    private function tapChain(HandlerInterface $handler): int
    {
        if ($this->discardsRecords($handler)) {
            return self::COVERED;
        }

        if ($handler instanceof ProcessingWrapper && $this->isTapped($handler)) {
            // Built by this tap, around a handler it has already been through.
            return self::COVERED;
        }

        if ($handler instanceof HandlerWrapper) {
            // It forwards its processor stack to the handler it wraps, so it
            // is covered exactly when that handler is.
            $wrapped = $this->wrappedHandlers($handler);

            return $wrapped === [] ? self::NO_STACK : $this->tapWrapped($handler, reset($wrapped));
        }

        $result = $handler instanceof ProcessableHandlerInterface
            ? $this->install($handler)
            : self::NO_STACK;

        foreach ($this->wrappedHandlers($handler) as $wrapped) {
            $this->tapWrapped($handler, $wrapped);
        }

        $this->tapFactory($handler);

        return $result;
    }

    /**
     * Tap a handler inside $wrapper. One that refuses the scrubber would run
     * its processors after whatever scrubbed further up, so it is swapped,
     * in place, for a wrapper running them ahead of the scrubber.
     *
     * @return int COVERED or NO_STACK, for what $wrapper now holds
     */
    private function tapWrapped(HandlerInterface $wrapper, HandlerInterface $wrapped): int
    {
        $result = $this->tapChain($wrapped);

        if ($result !== self::REFUSED) {
            return $result;
        }

        $this->replaceWrapped($wrapper, $wrapped, $this->wrap($wrapped));

        return self::COVERED;
    }

    /**
     * $handler behind a wrapper running, in order, any processors taken off
     * it, then the scrubber -- unless $handler runs the scrubber itself, after
     * the rest of its processors.
     */
    private function wrap(HandlerInterface $handler): ProcessingWrapper
    {
        $processors = $handler instanceof ProcessableHandlerInterface && isset(self::$refused[$handler])
            ? self::$refused[$handler]
            : [];

        if (! isset(self::$tapped[$handler])) {
            $processors[] = $this->scrubber();
        }

        $wrapper = new ProcessingWrapper($handler, $processors, onlyHandled: isset(self::$refused[$handler]) && self::$refused[$handler] !== []);
        self::$tapped ??= new WeakMap;
        self::$tapped[$wrapper] = true;

        return $wrapper;
    }

    /**
     * A wrapper given a factory closure builds its handler from the first
     * record it passes on, after the tap has run. Swap the factory for one
     * that taps the handler it builds, so processors on that handler can't
     * add unscrubbed data either.
     */
    private function tapFactory(HandlerInterface $handler): void
    {
        $wrapper = $this->wrapperClass($handler);

        if ($wrapper === null) {
            return;
        }

        $factory = $this->readWrapped($handler);

        if (! $factory instanceof \Closure) {
            return;
        }

        $tappingFactory = function (...$args) use ($factory) {
            $built = $factory(...$args);

            // Anything else is left for the wrapper to reject with its own error.
            return $built instanceof HandlerInterface ? $this->tapped($built) : $built;
        };

        $this->writeWrapped($handler, $tappingFactory);
    }

    private function isTapped(HandlerInterface $handler): bool
    {
        self::$tapped ??= new WeakMap;

        return isset(self::$tapped[$handler]);
    }

    private function discardsRecords(HandlerInterface $handler): bool
    {
        return $handler instanceof NullHandler || $handler instanceof NoopHandler;
    }

    /**
     * The handlers a known Monolog wrapper passes records to. A factory not
     * yet called yields nothing here; tapFactory() covers the handler it
     * builds. A wrapper not listed in WRAPPERS yields nothing either; the
     * scrubber on the wrapper itself still covers every record that reaches it.
     *
     * @return HandlerInterface[]
     */
    private function wrappedHandlers(HandlerInterface $handler): array
    {
        if ($this->wrapperClass($handler) === null) {
            return [];
        }

        $wrapped = $this->readWrapped($handler);

        return array_filter(
            is_array($wrapped) ? $wrapped : [$wrapped],
            fn ($inner) => $inner instanceof HandlerInterface
        );
    }

    /**
     * What a known wrapper holds: a handler, a list of handlers, or a factory
     * closure. Monolog offers no common accessor, and some getters build a
     * lazily created handler, so the property is read directly, in the scope
     * of the class declaring it.
     */
    private function readWrapped(HandlerInterface $handler): mixed
    {
        $wrapper = $this->wrapperClass($handler);
        $property = self::WRAPPERS[$wrapper];

        return \Closure::bind(fn () => $this->{$property}, $handler, $wrapper)();
    }

    private function writeWrapped(HandlerInterface $handler, mixed $value): void
    {
        $wrapper = $this->wrapperClass($handler);
        $property = self::WRAPPERS[$wrapper];

        \Closure::bind(fn () => $this->{$property} = $value, $handler, $wrapper)();
    }

    /**
     * Swap $old for $new where $wrapper holds it, keeping its position among
     * a group's handlers.
     */
    private function replaceWrapped(HandlerInterface $wrapper, HandlerInterface $old, HandlerInterface $new): void
    {
        $held = $this->readWrapped($wrapper);

        $this->writeWrapped($wrapper, is_array($held)
            ? array_map(fn ($inner) => $inner === $old ? $new : $inner, $held)
            : ($held === $old ? $new : $held));
    }

    /**
     * @return class-string|null the WRAPPERS entry $handler is an instance of
     */
    private function wrapperClass(HandlerInterface $handler): ?string
    {
        foreach (self::WRAPPERS as $wrapper => $property) {
            if ($handler instanceof $wrapper) {
                return $wrapper;
            }
        }

        return null;
    }

    /**
     * Scrubs a record with events carrying the "log" context, then restores
     * the context set before -- the outer record's, when an event listener
     * logs while one is being scrubbed.
     */
    private function scrubber(): callable
    {
        return fn ($record) => ScrubberService::withContext('log', fn () => Scrubber::processMessage($record));
    }

    /**
     * Monolog runs handler processors front to back and pushProcessor() adds to
     * the front, so a plain push would let every processor already on the
     * handler -- one registered by a tap listed before this one, say -- add data
     * after scrubbing. Place the scrubber at the back instead, keeping the
     * existing processors in their original order ahead of it.
     *
     * Never throws: Laravel would log through its emergency logger instead.
     *
     * @return int COVERED, or REFUSED when the stack would not take the
     *             scrubber at its back
     */
    private function install(ProcessableHandlerInterface $handler): int
    {
        self::$tapped ??= new WeakMap;
        self::$refused ??= new WeakMap;

        // Checked first: a handler that took the scrubber but not all of its
        // processors back is in both, and still needs a wrapper.
        if (isset(self::$refused[$handler])) {
            return self::REFUSED;
        }

        if (isset(self::$tapped[$handler])) {
            return self::COVERED;
        }

        $existing = [];

        try {
            // One pop beyond MAX_PROCESSORS, so a stack of exactly that many
            // reports itself empty.
            while (\count($existing) <= self::MAX_PROCESSORS) {
                $existing[] = $handler->popProcessor();
            }
            $emptied = false;
        } catch (LogicException) {
            $emptied = true;
        } catch (\Throwable) {
            $emptied = false;
        }

        if (! $emptied) {
            // Never reported empty: put back what came off and scrub in front,
            // after any it would not take back.
            self::$refused[$handler] = $this->restore($handler, $existing);

            return self::REFUSED;
        }

        try {
            $handler->pushProcessor($this->scrubber());
        } catch (\Throwable) {
            // Put back, its processors would run after a scrubber in front of
            // it. They run in that wrapper instead, ahead of the scrubber.
            self::$refused[$handler] = $existing;

            return self::REFUSED;
        }

        self::$tapped[$handler] = true;
        $unrestored = $this->restore($handler, $existing);

        if ($unrestored !== []) {
            // They run, in order, in a wrapper ahead of the rest, which run
            // on the handler, followed by the scrubber.
            self::$refused[$handler] = $unrestored;

            return self::REFUSED;
        }

        return self::COVERED;
    }

    /**
     * Push $processors, in the order they ran, back onto $handler: the last
     * to run first, since each push goes to the front. Once it refuses one,
     * that one and those before it can no longer run there in order, so none
     * of them is pushed.
     *
     * @param  callable[]  $processors  in the order they run
     * @return callable[] those not put back, in the order they run
     */
    private function restore(ProcessableHandlerInterface $handler, array $processors): array
    {
        for ($i = \count($processors) - 1; $i >= 0; $i--) {
            try {
                $handler->pushProcessor($processors[$i]);
            } catch (\Throwable) {
                return \array_slice($processors, 0, $i + 1);
            }
        }

        return [];
    }
}
