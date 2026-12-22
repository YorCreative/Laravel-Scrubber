<?php

namespace YorCreative\Scrubber\Tests\Feature;

use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\ScrubberServiceProvider;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\Fixtures\StubSecretProvider;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Fresh and previously published configs load short secrets by default.
 * Empty and blank values never load, whatever the threshold.
 */
#[Group('Feature')]
class SecretMinLengthContractTest extends TestCase
{
    /**
     * Every value the threshold has to decide on. Length is mb_strlen(): UTF-8
     * characters. A value that is not valid UTF-8 can count as fewer
     * characters than it has bytes -- an incomplete multibyte sequence counts
     * as one -- so a short binary value may be skipped. Measured on the
     * container's PHP 8.4; PHP 8.2's mbstring is not verified.
     */
    private const VALUES = [
        'three' => 'abc',
        'zero' => '0',
        'empty' => '',
        'blank' => " \t\r\n",
        'nul' => "\0\0\0\0\0",
        'four' => 'abcd',
        'umlauts' => 'äöü',            // 3 characters, 6 bytes
        'binary3' => "\xff\xfe\xfd",     // 3 bytes, not UTF-8
        'binary4' => "\xff\xfe\xfd\xfc", // 4 bytes, not UTF-8
        'truncated' => "\xe4\xb8\xe4\xb8\xe4\xb8", // 6 bytes, 3 characters: incomplete sequences
    ];

    private const LOADED_AT_FOUR = ['four', 'binary4'];

    private const LOADED_AT_ZERO = ['three', 'zero', 'four', 'umlauts', 'binary3', 'binary4', 'truncated'];

    private array $originalProviders;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.enabled', true);
        foreach (array_keys(SecretService::$providers) as $provider) {
            config()->set("scrubber.secret_manager.providers.{$provider}.enabled", false);
        }

        $this->originalProviders = SecretService::$providers;
        SecretService::$providers['stub'] = StubSecretProvider::class;
        StubSecretProvider::reset();
        StubSecretProvider::$entries = fn () => array_map(
            fn (string $name, string $value) => new Secret($name, $value),
            array_keys(self::VALUES),
            self::VALUES
        );
        config()->set('scrubber.secret_manager.providers.stub', ['enabled' => true, 'keys' => ['*']]);

        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);
    }

    protected function tearDown(): void
    {
        SecretService::$providers = $this->originalProviders;
        StubSecretProvider::reset();

        parent::tearDown();
    }

    /**
     * An application that published config/scrubber.php from v3.10.0, which
     * has a secret_manager array but no min_length in it. The package's
     * mergeConfigFrom() is shallow, so the application's secret_manager
     * array replaces the package's whole.
     */
    protected function usePublishedV310Config($app): void
    {
        $app['config']->set('scrubber', require dirname(__DIR__).'/Fixtures/config/scrubber-v3.10.0.php');

        // What the provider's register() does with a published file.
        (fn () => $this->mergeConfigFrom(dirname(__DIR__, 2).'/config/scrubber.php', 'scrubber'))
            ->call(new ScrubberServiceProvider($app));
    }

    /**
     * @return string[] the names of the secrets that became patterns
     */
    private function loaded(): array
    {
        return app(RegexRepository::class)->getRegexCollection()
            ->keys()
            ->filter(fn (string $key) => str_starts_with($key, 'secret::'))
            ->map(fn (string $key) => substr($key, strlen('secret::')))
            ->values()
            ->all();
    }

    public function test_a_fresh_install_loads_short_values(): void
    {
        $this->assertSame(0, config('scrubber.secret_manager.min_length'));

        $this->assertSame(self::LOADED_AT_ZERO, $this->loaded());
        $this->assertSame('**redacted** **redacted** **redacted**', Scrubber::processMessage('abc 0 abcd'));
    }

    #[DefineEnvironment('usePublishedV310Config')]
    public function test_a_config_published_without_the_key_keeps_redacting_short_values(): void
    {
        $this->assertArrayNotHasKey('min_length', config('scrubber.secret_manager'));
        // The rest of the published secret_manager array is the application's.
        $this->assertArrayNotHasKey('retry_after', config('scrubber.secret_manager'));

        $this->assertSame(self::LOADED_AT_ZERO, $this->loaded());
        $this->assertSame('**redacted** **redacted** **redacted**', Scrubber::processMessage('abc 0 abcd'));
    }

    public function test_an_explicit_four_skips_values_shorter_than_four(): void
    {
        config()->set('scrubber.secret_manager.min_length', 4);

        $this->assertSame(self::LOADED_AT_FOUR, $this->loaded());
        $this->assertSame('abc 0 **redacted**', Scrubber::processMessage('abc 0 abcd'));
    }

    #[DefineEnvironment('usePublishedV310Config')]
    public function test_a_published_config_can_opt_into_a_minimum(): void
    {
        config()->set('scrubber.secret_manager.min_length', 4);

        $this->assertSame(self::LOADED_AT_FOUR, $this->loaded());
    }

    public function test_the_config_loader_threshold_is_independent(): void
    {
        config()->set('scrubber.config_loader_min_length', 0);
        config()->set('scrubber.secret_manager.min_length', 4);

        $this->assertSame(self::LOADED_AT_FOUR, $this->loaded());

        config()->set('scrubber.config_loader_min_length', 10);
        config()->set('scrubber.secret_manager.min_length', 0);
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);

        $this->assertSame(self::LOADED_AT_ZERO, $this->loaded());
    }

    public function test_a_binary_value_of_truncated_multibyte_sequences_counts_fewer_characters_than_bytes(): void
    {
        $value = self::VALUES['truncated'];
        $this->assertSame(6, strlen($value));
        $this->assertSame(3, mb_strlen($value));

        config()->set('scrubber.secret_manager.min_length', 4);
        $this->assertNotContains('truncated', $this->loaded());

        config()->set('scrubber.secret_manager.min_length', 3);
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);

        $this->assertContains('truncated', $this->loaded());
    }

    public function test_the_secret_threshold_does_not_affect_the_config_loader(): void
    {
        config()->set('scrubber.config_loader', ['services.*.token']);
        config()->set('services.short.token', 'xyz');
        config()->set('services.long.token', 'config-token-1234');
        config()->set('scrubber.config_loader_min_length', 0);
        config()->set('scrubber.secret_manager.min_length', 10);

        $keys = app(RegexRepository::class)->getRegexCollection()->keys()->all();

        $this->assertContains('config::services.short.token', $keys);
        $this->assertContains('config::services.long.token', $keys);
        $this->assertSame([], $this->loaded(), 'Every secret value is shorter than 10.');
        $this->assertSame('**redacted** **redacted**', Scrubber::processMessage('xyz config-token-1234'));
    }
}
