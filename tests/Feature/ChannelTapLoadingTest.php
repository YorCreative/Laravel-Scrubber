<?php

namespace YorCreative\Scrubber\Tests\Feature;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Handlers\ScrubberTap;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\ScrubberServiceProvider;
use YorCreative\Scrubber\Strategies\TapLoader\TapLoaderStrategy;
use YorCreative\Scrubber\Tests\Fixtures\ObjectExtraProcessor;
use YorCreative\Scrubber\Tests\Fixtures\PushesObjectExtraTap;
use YorCreative\Scrubber\Tests\Fixtures\PushesSecretExtraTap;
use YorCreative\Scrubber\Tests\Fixtures\SecretExtraProcessor;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * The channel loaders run in the provider's boot, against the logging config
 * the application already has. They must add the scrubber to the selected
 * channels without dropping the taps the application put there.
 */
#[Group('ScrubLog')]
#[Group('Feature')]
class ChannelTapLoadingTest extends TestCase
{
    private const CHANNELS = ['first', 'second', 'unselected'];

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        @unlink($this->emergencyPath());

        $this->key = app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString();
        SecretExtraProcessor::$value = $this->key;
    }

    protected function tearDown(): void
    {
        ObjectExtraProcessor::$extra = [];
        @unlink($this->emergencyPath());

        parent::tearDown();
    }

    private function emergencyPath(): string
    {
        return sys_get_temp_dir().'/scrubber-emergency-'.getmypid().'.log';
    }

    /**
     * Application channels, each with an application tap, defined before the
     * provider boots. scrubber.tap_channels is left at its default (false).
     */
    protected function applicationChannels($app): void
    {
        foreach (self::CHANNELS as $channel) {
            $app['config']->set("logging.channels.$channel", [
                'driver' => 'monolog',
                'handler' => TestHandler::class,
                'tap' => [PushesSecretExtraTap::class, PushesObjectExtraTap::class],
            ]);
        }

        $app['config']->set('logging.channels.untapped', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ]);

        $app['config']->set('logging.channels.emergency.path', $this->emergencyPath());
    }

    protected function selectFirst($app): void
    {
        $this->applicationChannels($app);
        $app['config']->set('scrubber.tap_channels', ['first']);
    }

    protected function selectFirstAndSecond($app): void
    {
        $this->applicationChannels($app);
        $app['config']->set('scrubber.tap_channels', ['first', 'second']);
    }

    protected function selectEverything($app): void
    {
        $this->applicationChannels($app);
        $app['config']->set('scrubber.tap_channels', ['*']);
    }

    protected function selectFirstAlreadyListingTheScrubber($app): void
    {
        $this->applicationChannels($app);
        $app['config']->set('logging.channels.first.tap', [
            PushesSecretExtraTap::class,
            ScrubberTap::class,
            PushesObjectExtraTap::class,
        ]);
        $app['config']->set('scrubber.tap_channels', ['first']);
    }

    private function taps(string $channel): array
    {
        return config("logging.channels.$channel.tap") ?? [];
    }

    /**
     * Log through $channel and return what reached its TestHandler, after
     * checking Laravel built the configured channel rather than falling back
     * to its emergency logger.
     */
    private function logThrough(string $channel): LogRecord
    {
        ObjectExtraProcessor::$extra = ['failure' => new \RuntimeException('failed with '.$this->key)];
        Log::forgetChannel($channel);

        $logger = Log::channel($channel);
        $logger->info('key '.$this->key);

        $this->assertArrayHasKey($channel, Log::getChannels(), 'Laravel switched to its emergency logger.');
        $this->assertFileDoesNotExist($this->emergencyPath(), 'Laravel switched to its emergency logger.');

        $sink = $logger->getLogger()->getHandlers()[0];
        $this->assertInstanceOf(TestHandler::class, $sink);
        $this->assertCount(1, $sink->getRecords());

        return $sink->getRecords()[0];
    }

    private function assertScrubbed(LogRecord $record): void
    {
        $redacted = config('scrubber.redaction');

        $this->assertSame('key '.$redacted, $record->message);
        $this->assertSame($redacted, $record->extra['api_key'], 'The application tap\'s extra arrived unredacted.');
        $this->assertSame(\RuntimeException::class, $record->extra['failure']['class']);
        $this->assertSame('failed with '.$redacted, $record->extra['failure']['message']);
    }

    private function assertUnscrubbed(LogRecord $record): void
    {
        $this->assertSame('key '.$this->key, $record->message);
        $this->assertSame($this->key, $record->extra['api_key'], 'The application tap did not run.');
    }

    #[DefineEnvironment('selectFirst')]
    public function test_a_single_selected_channel_keeps_its_application_taps(): void
    {
        $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class, ScrubberTap::class], $this->taps('first'));

        $this->assertScrubbed($this->logThrough('first'));
    }

    #[DefineEnvironment('selectFirst')]
    public function test_an_unselected_channel_is_untouched(): void
    {
        $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class], $this->taps('second'));
        $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class], $this->taps('unselected'));
        $this->assertArrayNotHasKey('tap', config('logging.channels.untapped'));

        $this->assertUnscrubbed($this->logThrough('unselected'));
    }

    #[DefineEnvironment('selectFirstAndSecond')]
    public function test_multiple_selected_channels_keep_their_application_taps(): void
    {
        foreach (['first', 'second'] as $channel) {
            $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class, ScrubberTap::class], $this->taps($channel));
            $this->assertScrubbed($this->logThrough($channel));
        }

        $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class], $this->taps('unselected'));
        $this->assertUnscrubbed($this->logThrough('unselected'));
    }

    #[DefineEnvironment('selectEverything')]
    public function test_a_wildcard_keeps_every_channels_application_taps(): void
    {
        foreach (self::CHANNELS as $channel) {
            $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class, ScrubberTap::class], $this->taps($channel));
            $this->assertScrubbed($this->logThrough($channel));
        }

        $this->assertSame([ScrubberTap::class], $this->taps('untapped'));

        foreach (config('logging.channels') as $name => $channel) {
            $this->assertSame(1, $this->scrubberTaps($channel['tap'] ?? []), $name);
        }
    }

    #[DefineEnvironment('applicationChannels')]
    public function test_the_disabled_default_leaves_every_channel_alone(): void
    {
        $this->assertFalse(config('scrubber.tap_channels'));

        foreach (self::CHANNELS as $channel) {
            $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class], $this->taps($channel));
        }

        foreach (config('logging.channels') as $name => $channel) {
            $this->assertSame(0, $this->scrubberTaps($channel['tap'] ?? []), $name);
        }

        $this->assertUnscrubbed($this->logThrough('first'));
    }

    #[DefineEnvironment('selectFirst')]
    public function test_loading_again_installs_the_scrubber_once(): void
    {
        app(TapLoaderStrategy::class)->load(app('config'));
        (new ScrubberServiceProvider(app()))->boot();
        app()->register(ScrubberServiceProvider::class, true);

        $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class, ScrubberTap::class], $this->taps('first'));
        $this->assertScrubbed($this->logThrough('first'));
    }

    #[DefineEnvironment('selectEverything')]
    public function test_loading_a_wildcard_again_installs_the_scrubber_once(): void
    {
        app(TapLoaderStrategy::class)->load(app('config'));
        (new ScrubberServiceProvider(app()))->boot();

        foreach (config('logging.channels') as $name => $channel) {
            $this->assertSame(1, $this->scrubberTaps($channel['tap'] ?? []), $name);
        }

        $this->assertSame([PushesSecretExtraTap::class, PushesObjectExtraTap::class, ScrubberTap::class], $this->taps('first'));
    }

    #[DefineEnvironment('selectFirstAlreadyListingTheScrubber')]
    public function test_a_scrubber_the_application_listed_itself_is_not_added_again(): void
    {
        $this->assertSame([PushesSecretExtraTap::class, ScrubberTap::class, PushesObjectExtraTap::class], $this->taps('first'));

        $this->assertScrubbed($this->logThrough('first'));
    }

    private function scrubberTaps(array $taps): int
    {
        return \count(array_filter($taps, fn ($tap) => $tap === ScrubberTap::class));
    }
}
