<?php

namespace YorCreative\Scrubber\Tests\Feature;

use Closure;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\BufferHandler;
use Monolog\Handler\FallbackGroupHandler;
use Monolog\Handler\FilterHandler;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Handler\GroupHandler;
use Monolog\Handler\HandlerWrapper;
use Monolog\Handler\NullHandler;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use YorCreative\Scrubber\Handlers\ProcessingWrapper;
use YorCreative\Scrubber\Handlers\ScrubberTap;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Tests\Fixtures\BatchBypassHandler;
use YorCreative\Scrubber\Tests\Fixtures\EndlessProcessorStackHandler;
use YorCreative\Scrubber\Tests\Fixtures\FailingHandler;
use YorCreative\Scrubber\Tests\Fixtures\FormattableRecordingHandler;
use YorCreative\Scrubber\Tests\Fixtures\PickyProcessorStackHandler;
use YorCreative\Scrubber\Tests\Fixtures\RecordingHandler;
use YorCreative\Scrubber\Tests\Fixtures\RefusingProcessorStackHandler;
use YorCreative\Scrubber\Tests\Fixtures\SecretExtraProcessor;
use YorCreative\Scrubber\Tests\Fixtures\WrappedChannelFactory;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('ScrubLog')]
#[Group('Feature')]
class ScrubberTapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        RecordingHandler::$records = [];
        RecordingHandler::$bubble = true;

        @unlink($this->emergencyPath());
        config()->set('logging.channels.emergency.path', $this->emergencyPath());
    }

    protected function tearDown(): void
    {
        @unlink($this->emergencyPath());

        parent::tearDown();
    }

    private function emergencyPath(): string
    {
        return sys_get_temp_dir().'/scrubber-tap-emergency-'.getmypid().'.log';
    }

    /**
     * Laravel built and cached the channel itself: a tap that throws makes it
     * log through its emergency logger instead, unscrubbed.
     */
    private function assertNoEmergencyLogger(string $channel = 'wrapped'): void
    {
        $this->assertArrayHasKey($channel, Log::getChannels(), 'Laravel switched to its emergency logger.');
        $this->assertFileDoesNotExist($this->emergencyPath(), 'Laravel switched to its emergency logger.');
    }

    private function channelWithHandler(string $handler): void
    {
        config()->set('logging.channels.custom', [
            'driver' => 'monolog',
            'handler' => $handler,
            'tap' => [ScrubberTap::class],
        ]);

        Log::forgetChannel('custom');
    }

    public function test_a_handler_without_a_processor_stack_still_receives_scrubbed_records(): void
    {
        $key = app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString();
        $this->channelWithHandler(RecordingHandler::class);

        Log::channel('custom')->info('key '.$key, ['nested' => $key]);

        $this->assertCount(1, RecordingHandler::$records);
        $this->assertSame('key '.config('scrubber.redaction'), RecordingHandler::$records[0]->message);
        $this->assertSame(config('scrubber.redaction'), RecordingHandler::$records[0]->context['nested']);
    }

    /**
     * Log through a custom channel whose single top-level handler is $build().
     */
    private function wrappedChannel(Closure $build): LoggerInterface
    {
        WrappedChannelFactory::$build = $build;
        config()->set('logging.channels.wrapped', [
            'driver' => 'custom',
            'via' => WrappedChannelFactory::class,
            'tap' => [ScrubberTap::class],
        ]);
        Log::forgetChannel('wrapped');

        return Log::channel('wrapped');
    }

    private function key(): string
    {
        return app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString();
    }

    public function test_processors_on_an_inner_handler_cannot_add_unscrubbed_data(): void
    {
        SecretExtraProcessor::$value = $this->key();
        $inner = (new TestHandler)->pushProcessor(new SecretExtraProcessor);

        $this->wrappedChannel(fn () => new FingersCrossedHandler($inner, Level::Debug))->info('hello');

        $this->assertSame(config('scrubber.redaction'), $inner->getRecords()[0]->extra['api_key']);
    }

    public function test_a_batch_to_a_handler_that_skips_processors_is_scrubbed(): void
    {
        $leaf = new BatchBypassHandler;

        $this->wrappedChannel(fn () => new BufferHandler($leaf))->info('key '.$this->key());
        Log::channel('wrapped')->getLogger()->close();

        $this->assertSame('key '.config('scrubber.redaction'), $leaf->getRecords()[0]->message);
    }

    public function test_an_intermediate_wrapper_cannot_add_unscrubbed_data_to_a_batch(): void
    {
        SecretExtraProcessor::$value = $this->key();
        $leaf = new BatchBypassHandler;
        $group = (new GroupHandler([$leaf]))->pushProcessor(new SecretExtraProcessor);

        $channel = $this->wrappedChannel(fn () => new FingersCrossedHandler($group, Level::Error));
        $channel->info('buffered');
        $channel->error('activates the buffer');

        $this->assertSame(config('scrubber.redaction'), $leaf->getRecords()[0]->extra['api_key']);
    }

    public function test_processors_on_a_handler_built_by_a_factory_cannot_add_unscrubbed_data(): void
    {
        SecretExtraProcessor::$value = $this->key();
        $inner = (new TestHandler)->pushProcessor(new SecretExtraProcessor);

        $channel = $this->wrappedChannel(fn () => new FingersCrossedHandler(fn () => $inner, Level::Error));
        $channel->info('buffered');
        $channel->error('activates the buffer');
        $channel->info('passed straight through');

        $this->assertCount(3, $inner->getRecords());
        foreach ($inner->getRecords() as $record) {
            $this->assertSame(config('scrubber.redaction'), $record->extra['api_key'], $record->message);
        }
    }

    public function test_a_handler_built_by_a_factory_cannot_add_unscrubbed_data_to_a_batch(): void
    {
        SecretExtraProcessor::$value = $this->key();
        $leaf = new BatchBypassHandler;
        $group = (new GroupHandler([$leaf]))->pushProcessor(new SecretExtraProcessor);

        $channel = $this->wrappedChannel(fn () => new FingersCrossedHandler(fn () => $group, Level::Error));
        $channel->info('buffered');
        $channel->error('activates the buffer');

        $this->assertCount(2, $leaf->getRecords());
        foreach ($leaf->getRecords() as $record) {
            $this->assertSame(config('scrubber.redaction'), $record->extra['api_key'], $record->message);
        }
    }

    public function test_a_filter_handler_factory_is_tapped_too(): void
    {
        SecretExtraProcessor::$value = $this->key();
        $inner = (new TestHandler)->pushProcessor(new SecretExtraProcessor);

        $this->wrappedChannel(fn () => new FilterHandler(fn () => $inner))->info('hello');

        $this->assertSame(config('scrubber.redaction'), $inner->getRecords()[0]->extra['api_key']);
    }

    public function test_a_handler_shared_by_two_tapped_channels_is_scrubbed_once(): void
    {
        config()->set('logging.channels.single_tapped', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
            'tap' => [ScrubberTap::class],
        ]);
        config()->set('logging.channels.stacked', [
            'driver' => 'stack',
            'channels' => ['single_tapped'],
            'tap' => [ScrubberTap::class],
        ]);
        Log::forgetChannel('single_tapped');
        Log::forgetChannel('stacked');

        $handler = Log::channel('stacked')->getLogger()->getHandlers()[0];

        $processors = 0;
        try {
            while (true) {
                $handler->popProcessor();
                $processors++;
            }
        } catch (\LogicException) {
            // The stack is empty.
        }

        $this->assertSame(1, $processors);
    }

    public function test_a_handler_wrapper_around_a_handler_without_a_processor_stack_is_scrubbed(): void
    {
        $this->wrappedChannel(fn () => new HandlerWrapper(new RecordingHandler))->info('key '.$this->key());

        $this->assertCount(1, RecordingHandler::$records);
        $this->assertSame('key '.config('scrubber.redaction'), RecordingHandler::$records[0]->message);
    }

    public function test_a_nested_handler_wrapper_around_a_handler_without_a_processor_stack_is_scrubbed(): void
    {
        $this->wrappedChannel(fn () => new GroupHandler([new HandlerWrapper(new RecordingHandler)]))->info('key '.$this->key());

        $this->assertCount(1, RecordingHandler::$records);
        $this->assertSame('key '.config('scrubber.redaction'), RecordingHandler::$records[0]->message);
    }

    public function test_a_wrapped_handler_that_stops_bubbling_still_stops_it(): void
    {
        RecordingHandler::$bubble = false;
        $next = new TestHandler;

        $this->wrappedChannel(fn () => [new RecordingHandler, $next])->info('hello');

        $this->assertCount(1, RecordingHandler::$records);
        $this->assertCount(0, $next->getRecords(), 'A record went past a handler that stops bubbling.');
    }

    public function test_a_processor_stack_that_never_empties_does_not_hang_the_tap(): void
    {
        $handler = new EndlessProcessorStackHandler;

        $this->wrappedChannel(fn () => $handler)->info('key '.$this->key());

        $this->assertLessThan(10000, $handler->pops);
        $this->assertSame('key '.config('scrubber.redaction'), $handler->getRecords()[0]->message);
    }

    public function test_a_null_handler_is_left_alone(): void
    {
        $this->channelWithHandler(NullHandler::class);

        $handlers = Log::channel('custom')->getLogger()->getHandlers();

        $this->assertCount(1, $handlers);
        $this->assertTrue($handlers[0] instanceof NullHandler, get_class($handlers[0]));
    }

    public function test_the_wrapper_forwards_the_wrapped_handlers_formatter(): void
    {
        $inner = new FormattableRecordingHandler;
        $wrapper = $this->wrappedChannel(fn () => $inner)->getLogger()->getHandlers()[0];

        $this->assertInstanceOf(ProcessingWrapper::class, $wrapper);
        $this->assertSame($inner->getFormatter(), $wrapper->getFormatter());

        $json = new JsonFormatter;
        $wrapper->setFormatter($json);

        $this->assertSame($json, $inner->getFormatter());
        $this->assertSame($json, $wrapper->getFormatter());
    }

    public function test_the_wrapper_refuses_a_formatter_the_wrapped_handler_cannot_take(): void
    {
        $wrapper = $this->wrappedChannel(fn () => new RecordingHandler)->getLogger()->getHandlers()[0];

        $this->assertInstanceOf(ProcessingWrapper::class, $wrapper);

        $this->expectException(\LogicException::class);
        $wrapper->getFormatter();
    }

    /**
     * A handler's processors, in the order they run, left in place.
     *
     * @return callable[]
     */
    private function processorsOf(ProcessableHandlerInterface $handler): array
    {
        $processors = [];
        try {
            while (true) {
                $processors[] = $handler->popProcessor();
            }
        } catch (\LogicException) {
            // The stack is empty.
        }

        foreach (array_reverse($processors) as $processor) {
            $handler->pushProcessor($processor);
        }

        return $processors;
    }

    /**
     * A TestHandler carrying exactly 256 processors, the last to run adding
     * the key to extra.
     */
    private function handlerWith256Processors(): TestHandler
    {
        SecretExtraProcessor::$value = $this->key();
        $handler = (new TestHandler)->pushProcessor(new SecretExtraProcessor);

        for ($i = 1; $i < 256; $i++) {
            $handler->pushProcessor(fn (LogRecord $record) => $record);
        }

        return $handler;
    }

    private function assertScrubbedWithExtra(LogRecord $record): void
    {
        $this->assertSame('key '.config('scrubber.redaction'), $record->message);
        $this->assertSame(config('scrubber.redaction'), $record->extra['api_key'], 'A processor added data after the scrubber ran.');
    }

    public function test_a_finite_stack_of_exactly_256_processors_takes_the_scrubber_after_them(): void
    {
        $handler = $this->handlerWith256Processors();
        $before = $this->processorsOf($handler);

        $channel = $this->wrappedChannel(fn () => $handler);
        $channel->info('key '.$this->key());

        $this->assertNoEmergencyLogger();
        $this->assertSame($handler, $channel->getLogger()->getHandlers()[0], 'The handler was put behind a wrapper.');
        $this->assertScrubbedWithExtra($handler->getRecords()[0]);

        $after = $this->processorsOf($handler);
        $this->assertCount(257, $after);
        $this->assertSame($before, \array_slice($after, 0, 256), 'The handler\'s own processors changed order.');
    }

    public function test_a_buffered_batch_to_a_stack_of_exactly_256_processors_is_scrubbed_after_them(): void
    {
        $handler = $this->handlerWith256Processors();

        $channel = $this->wrappedChannel(fn () => new BufferHandler($handler));
        $channel->info('key '.$this->key());
        $channel->getLogger()->close();

        $this->assertNoEmergencyLogger();
        $this->assertCount(1, $handler->getRecords());
        $this->assertScrubbedWithExtra($handler->getRecords()[0]);
    }

    /**
     * A handler refusing the scrubber, whose own processors record the order
     * they ran in, the last one adding the key.
     */
    private function refusingHandler(bool $bubble = true, ?int &$runs = null): RefusingProcessorStackHandler
    {
        SecretExtraProcessor::$value = $this->key();
        $runs = 0;

        return new RefusingProcessorStackHandler([
            function (LogRecord $record) use (&$runs) {
                $runs++;

                return $record->with(extra: [...$record->extra, 'order' => ['first']]);
            },
            fn (LogRecord $record) => $record->with(extra: [...$record->extra, 'order' => [...$record->extra['order'], 'second']]),
            new SecretExtraProcessor,
        ], $bubble);
    }

    private function assertDeliveredScrubbed(RefusingProcessorStackHandler $handler, int $records = 1, string $channel = 'wrapped'): void
    {
        $this->assertNoEmergencyLogger($channel);
        $this->assertCount($records, $handler->getRecords());

        foreach ($handler->getRecords() as $record) {
            $this->assertSame(['first', 'second'], $record->extra['order'], 'The handler\'s own processors changed order.');
            $this->assertSame(config('scrubber.redaction'), $record->extra['api_key'], 'A processor added data after the scrubber ran.');
            $this->assertStringNotContainsString($this->key(), $record->message);
        }
    }

    public function test_a_top_level_handler_that_refuses_the_scrubber_still_writes_scrubbed_records(): void
    {
        $handler = $this->refusingHandler();

        $this->wrappedChannel(fn () => $handler)->info('key '.$this->key());

        $this->assertDeliveredScrubbed($handler);
    }

    public function test_a_nested_handler_that_refuses_the_scrubber_still_writes_scrubbed_records(): void
    {
        $handler = $this->refusingHandler();

        $this->wrappedChannel(fn () => new GroupHandler([$handler]))->info('key '.$this->key());

        $this->assertDeliveredScrubbed($handler);
    }

    public function test_a_handler_wrapper_around_a_handler_that_refuses_the_scrubber_is_scrubbed(): void
    {
        $handler = $this->refusingHandler(runs: $runs);

        $this->wrappedChannel(fn () => new HandlerWrapper($handler))->info('key '.$this->key());

        $this->assertDeliveredScrubbed($handler);
        $this->assertSame(1, $runs, 'The handler\'s own processors ran more than once.');
    }

    public function test_a_buffered_batch_to_a_handler_that_refuses_the_scrubber_is_scrubbed(): void
    {
        $handler = $this->refusingHandler();

        $channel = $this->wrappedChannel(fn () => new BufferHandler($handler));
        $channel->info('key '.$this->key());
        $channel->info('again '.$this->key());
        $channel->getLogger()->close();

        $this->assertDeliveredScrubbed($handler, 2);
    }

    public function test_a_handler_a_factory_builds_that_refuses_the_scrubber_is_scrubbed(): void
    {
        $handler = $this->refusingHandler();

        $channel = $this->wrappedChannel(fn () => new FingersCrossedHandler(fn () => $handler, Level::Error));
        $channel->info('buffered '.$this->key());
        $channel->error('activates '.$this->key());
        $channel->info('passed straight through '.$this->key());

        $this->assertDeliveredScrubbed($handler, 3);
    }

    public function test_a_fallback_group_falls_back_to_a_handler_that_refuses_the_scrubber_with_scrubbed_records(): void
    {
        $handler = $this->refusingHandler();

        $this->wrappedChannel(fn () => new FallbackGroupHandler([new FailingHandler, $handler]))->info('key '.$this->key());

        $this->assertDeliveredScrubbed($handler);
    }

    public function test_a_stack_that_ignores_exceptions_scrubs_a_handler_that_refuses_the_scrubber(): void
    {
        $handler = $this->refusingHandler();
        WrappedChannelFactory::$build = fn () => $handler;
        config()->set('logging.channels.untapped', ['driver' => 'custom', 'via' => WrappedChannelFactory::class]);
        config()->set('logging.channels.ignoring', [
            'driver' => 'stack',
            'channels' => ['untapped'],
            'ignore_exceptions' => true,
            'tap' => [ScrubberTap::class],
        ]);
        Log::forgetChannel('untapped');
        Log::forgetChannel('ignoring');

        $channel = Log::channel('ignoring');
        $channel->info('key '.$this->key());

        $this->assertInstanceOf(WhatFailureGroupHandler::class, $channel->getLogger()->getHandlers()[0]);
        $this->assertDeliveredScrubbed($handler, channel: 'ignoring');
    }

    public function test_a_handler_that_refuses_the_scrubber_shared_by_two_tapped_channels_runs_its_processors_once_per_record(): void
    {
        $handler = $this->refusingHandler(runs: $runs);
        $this->wrappedChannel(fn () => $handler);
        config()->set('logging.channels.stacked', [
            'driver' => 'stack',
            'channels' => ['wrapped'],
            'tap' => [ScrubberTap::class],
        ]);
        Log::forgetChannel('stacked');

        Log::channel('wrapped')->info('key '.$this->key());
        Log::channel('stacked')->info('key '.$this->key());

        $this->assertNoEmergencyLogger();
        $this->assertNoEmergencyLogger('stacked');
        $this->assertDeliveredScrubbed($handler, 2);
        $this->assertSame(2, $runs, 'The handler\'s own processors did not run exactly once per record.');
    }

    public function test_a_handler_that_refuses_the_scrubber_and_stops_bubbling_still_stops_it(): void
    {
        $handler = $this->refusingHandler(bubble: false);
        $next = new TestHandler;

        $this->wrappedChannel(fn () => [$handler, $next])->info('key '.$this->key());

        $this->assertDeliveredScrubbed($handler);
        $this->assertCount(0, $next->getRecords(), 'A record went past a handler that stops bubbling.');
    }

    public function test_a_handler_that_refuses_the_scrubber_and_bubbles_still_lets_records_through(): void
    {
        $handler = $this->refusingHandler();
        $next = new TestHandler;

        $this->wrappedChannel(fn () => [$handler, $next])->info('key '.$this->key());

        $this->assertDeliveredScrubbed($handler);
        $this->assertCount(1, $next->getRecords());
    }

    public function test_a_handler_that_refuses_the_scrubber_keeps_its_formatter_reset_and_close(): void
    {
        $top = $this->refusingHandler();
        $nested = $this->refusingHandler();
        $group = new GroupHandler([$nested]);

        $logger = $this->wrappedChannel(fn () => [$top, $group])->getLogger();
        $wrapper = $logger->getHandlers()[0];

        $this->assertSame($top->getFormatter(), $wrapper->getFormatter());

        $json = new JsonFormatter;
        $wrapper->setFormatter($json);
        $group->setFormatter($json);
        $this->assertSame($json, $top->getFormatter());
        $this->assertSame($json, $nested->getFormatter());

        $logger->reset();
        $this->assertSame(1, $top->resets);
        $this->assertSame(1, $nested->resets);

        $logger->close();
        $this->assertSame(1, $top->closed);
        $this->assertSame(1, $nested->closed);
        $this->assertNoEmergencyLogger();
    }

    public function test_a_nested_processor_stack_that_never_empties_does_not_hang_the_tap(): void
    {
        $handler = new EndlessProcessorStackHandler;

        $this->wrappedChannel(fn () => new GroupHandler([$handler]))->info('key '.$this->key());

        $this->assertNoEmergencyLogger();
        $this->assertLessThan(10000, $handler->pops);
        $this->assertSame('key '.config('scrubber.redaction'), $handler->getRecords()[0]->message);
    }

    /**
     * A handler refusing the scrubber that only takes errors, its one
     * processor counting its runs.
     */
    private function refusingErrorHandler(?int &$runs = null): RefusingProcessorStackHandler
    {
        $runs = 0;

        return new RefusingProcessorStackHandler([function (LogRecord $record) use (&$runs) {
            $runs++;

            return $record;
        }], level: Level::Error);
    }

    public function test_a_handler_that_refuses_the_scrubber_does_not_run_its_processors_for_a_record_it_ignores(): void
    {
        $handler = $this->refusingErrorHandler($runs);
        // Monolog asks a handler whether it handles a record only until a
        // handler ahead of it has: Laravel's context processor makes it ask.
        $before = new TestHandler;
        $after = new TestHandler;
        $once = array_sum(Scrubber::test('key '.$this->key())['patterns']);
        Scrubber::resetStats();

        $this->wrappedChannel(fn () => [$before, $handler, $after])->info('key '.$this->key());

        $this->assertNoEmergencyLogger();
        $this->assertSame(0, $runs, 'Its processors ran for a record it does not handle.');
        $this->assertCount(0, $handler->getRecords());
        $this->assertCount(1, $after->getRecords(), 'The record no longer bubbled past it.');
        $this->assertSame('key '.config('scrubber.redaction'), $after->getRecords()[0]->message);
        $this->assertSame(2 * $once, Scrubber::getStats()['total_scrubs'], 'A record it does not handle was scrubbed for it.');
    }

    public function test_a_nested_handler_that_refuses_the_scrubber_does_not_run_its_processors_for_a_record_it_ignores(): void
    {
        $handler = $this->refusingErrorHandler($runs);

        // A group passes every record to every handler it holds.
        $channel = $this->wrappedChannel(fn () => new GroupHandler([new TestHandler, $handler]));
        $channel->info('key '.$this->key());
        $channel->error('key '.$this->key());

        $this->assertNoEmergencyLogger();
        $this->assertSame(1, $runs, 'Its processors ran for a record it does not handle.');
        $this->assertCount(1, $handler->getRecords());
        $this->assertSame('key '.config('scrubber.redaction'), $handler->getRecords()[0]->message);
    }

    public function test_a_buffered_batch_runs_a_refusing_handlers_processors_only_for_records_it_handles(): void
    {
        $handler = $this->refusingErrorHandler($runs);

        $channel = $this->wrappedChannel(fn () => new BufferHandler($handler));
        $channel->info('key '.$this->key());
        $channel->error('key '.$this->key());
        $channel->getLogger()->close();

        $this->assertNoEmergencyLogger();
        $this->assertSame(1, $runs);
        $this->assertCount(1, $handler->getRecords());
        $this->assertSame('key '.config('scrubber.redaction'), $handler->getRecords()[0]->message);
    }

    /**
     * Three processors recording the order they ran in, the last adding the
     * key when $addsKey.
     *
     * @return callable[]
     */
    private function orderedProcessors(bool $addsKey): array
    {
        SecretExtraProcessor::$value = $this->key();

        return [
            fn (LogRecord $record) => $record->with(extra: [...$record->extra, 'order' => ['first']]),
            fn (LogRecord $record) => $record->with(extra: [...$record->extra, 'order' => [...$record->extra['order'], 'second']]),
            function (LogRecord $record) use ($addsKey) {
                $record = $record->with(extra: [...$record->extra, 'order' => [...$record->extra['order'], 'third']]);

                return $addsKey ? (new SecretExtraProcessor)($record) : $record;
            },
        ];
    }

    public function test_processors_a_handler_will_not_take_back_run_ahead_of_it_in_order(): void
    {
        [$first, $second, $third] = $processors = $this->orderedProcessors(addsKey: true);
        $handler = new PickyProcessorStackHandler($processors, refuse: [$second]);

        $channel = $this->wrappedChannel(fn () => $handler);
        $channel->info('key '.$this->key());

        $this->assertNoEmergencyLogger();
        $wrapper = $channel->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(ProcessingWrapper::class, $wrapper);
        // The handler scrubs after its own processors, so the wrapper only
        // runs those it would not take back.
        $this->assertSame([$first, $second], $this->processorsOf($wrapper));
        $this->assertCount(2, $this->processorsOf($handler));
        $this->assertSame($third, $this->processorsOf($handler)[0]);

        $record = $handler->getRecords()[0];
        $this->assertSame(['first', 'second', 'third'], $record->extra['order'], 'A processor was lost or changed order.');
        $this->assertScrubbedWithExtra($record);
    }

    public function test_processors_a_stack_that_never_empties_will_not_take_back_run_ahead_of_it_in_order(): void
    {
        [, $second] = $processors = $this->orderedProcessors(addsKey: false);
        $handler = new PickyProcessorStackHandler($processors, refuse: [$second], popFailsAt: 3);

        $this->wrappedChannel(fn () => $handler)->info('key '.$this->key());

        $this->assertNoEmergencyLogger();
        $record = $handler->getRecords()[0];
        $this->assertSame(['first', 'second', 'third'], $record->extra['order'], 'A processor was lost or changed order.');
        $this->assertSame('key '.config('scrubber.redaction'), $record->message);
    }

    /**
     * Laravel takes no taps from the array given to Log::build().
     */
    public function test_an_on_demand_channel_can_be_tapped_by_hand(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'scrubber-build-');

        try {
            tap(Log::build(['driver' => 'single', 'path' => $path]), new ScrubberTap)->info('mail user@example.com');

            $this->assertStringContainsString('mail **redacted**', (string) file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
