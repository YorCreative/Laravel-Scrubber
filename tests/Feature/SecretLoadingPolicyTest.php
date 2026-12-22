<?php

namespace YorCreative\Scrubber\Tests\Feature;

use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\NormalizerFormatter;
use RuntimeException;
use YorCreative\Scrubber\Exceptions\SecretDepthLimitException;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretValueExtractor;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\Fixtures\SecretExtraProcessor;
use YorCreative\Scrubber\Tests\Fixtures\StubSecretProvider;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Strict and continue policies applied at the failing item, and what the
 * resulting diagnostics carry. Every sentinel below is a harmless string that
 * must never reach an exception or a log sink.
 */
class SecretLoadingPolicyTest extends TestCase
{
    private const GOOD_1 = 'good-secret-1a2b';

    private const GOOD_2 = 'good-secret-3c4d';

    private const BAD_ENTRY = 'bad-entry-sentinel-9f3e';

    private const FIELD = 'field-sentinel-0d1e';

    private const UPSTREAM = 'upstream-body-sentinel-5b6a';

    private const LOGGED = 'logged-content-sentinel-7c8d';

    private array $originalProviders;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.retry_after', 30);
        foreach (array_keys(SecretService::$providers) as $provider) {
            config()->set("scrubber.secret_manager.providers.{$provider}.enabled", false);
        }

        $this->originalProviders = SecretService::$providers;
        SecretService::$providers['stub'] = StubSecretProvider::class;
        StubSecretProvider::reset();
        config()->set('scrubber.secret_manager.providers.stub', ['enabled' => true, 'keys' => ['*']]);

        $this->rebuildRepository();
    }

    protected function tearDown(): void
    {
        SecretService::$providers = $this->originalProviders;
        StubSecretProvider::reset();

        parent::tearDown();
    }

    private function rebuildRepository(): void
    {
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);
    }

    private function strict(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
    }

    private function continueOnFailure(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', true);
    }

    private function healthyEntries(): void
    {
        StubSecretProvider::$entries = fn () => [new Secret('first', self::GOOD_1), new Secret('second', self::GOOD_2)];
    }

    /**
     * good, bad, good: the bad entry is something other than a Secret.
     */
    private function entriesWithABadOne(): void
    {
        StubSecretProvider::$entries = fn () => [new Secret('first', self::GOOD_1), self::BAD_ENTRY, new Secret('second', self::GOOD_2)];
    }

    /**
     * good, bad, good: the bad entry is a Secret that cannot be decrypted, and
     * its name is JSON field text.
     */
    private function entriesWithAnUndecryptableOne(): void
    {
        StubSecretProvider::$entries = fn () => [
            new Secret('first', self::GOOD_1),
            new class('bundle.'.self::FIELD, 'unused') extends Secret
            {
                public function getVariable(): string
                {
                    return 'not-a-ciphertext';
                }
            },
            new Secret('second', self::GOOD_2),
        ];
    }

    private function assertSafe(string $output): void
    {
        foreach ([self::GOOD_1, self::GOOD_2, self::BAD_ENTRY, self::FIELD, self::UPSTREAM, self::LOGGED] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $output);
        }
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B-\x1F\x7F]/', $output, 'A control character reached a diagnostic.');
    }

    private function assertSafeException(\Throwable $e): void
    {
        $this->assertSafe((string) $e);

        $record = $this->getTestLogRecord(new \DateTimeImmutable, 'Secret loading failed', ['exception' => $e]);
        $this->assertSafe(json_encode((new NormalizerFormatter)->format($record)['context'], JSON_THROW_ON_ERROR));
    }

    private function assertRecordsSafe(array $records): void
    {
        foreach ($records as $record) {
            $this->assertSafe(json_encode($record->toArray(), JSON_THROW_ON_ERROR));
        }
    }

    private function captureFailure(callable $callback): SecretProviderException
    {
        try {
            $callback();
        } catch (SecretProviderException $e) {
            return $e;
        }

        $this->fail('Expected a SecretProviderException.');
    }

    // --- SecretService: enabled, unregistered providers -------------------

    public function test_strict_mode_fails_on_an_enabled_unregistered_provider(): void
    {
        $this->strict();
        config()->set('scrubber.secret_manager.providers.typo', ['enabled' => true]);
        $this->healthyEntries();

        $e = $this->captureFailure(fn () => app(RegexRepository::class));

        $this->assertSame('Scrubber: failed to load secrets from provider typo: provider is not registered', $e->getMessage());
        $this->assertSame('typo', $e->getProvider());
        $this->assertSame('provider is not registered', $e->getCategory());
        $this->assertNull($e->getPrevious());
        $this->assertSafeException($e);
    }

    public function test_get_enabled_providers_throws_in_strict_mode_for_an_unregistered_provider(): void
    {
        $this->strict();
        config()->set('scrubber.secret_manager.providers.typo', ['enabled' => true]);

        $this->expectException(SecretProviderException::class);
        $this->expectExceptionMessage('provider typo: provider is not registered');

        SecretService::getEnabledProviders();
    }

    public function test_continue_mode_warns_about_an_unregistered_provider_and_loads_a_healthy_one(): void
    {
        $this->continueOnFailure();
        // Configured ahead of the healthy provider.
        config()->set('scrubber.secret_manager.providers', [
            'typo' => ['enabled' => true],
            'stub' => ['enabled' => true, 'keys' => ['*']],
        ]);
        $this->healthyEntries();
        $handler = $this->scrubbedLogChannel();

        Log::info('hello '.self::GOOD_1.' '.self::GOOD_2);

        $messages = array_map(fn ($record) => $record->message, $handler->getRecords());
        $this->assertSame([
            'Scrubber: failed to load secrets from provider typo: provider is not registered',
            'hello **redacted** **redacted**',
        ], $messages);
    }

    public function test_a_disabled_unregistered_provider_is_inert(): void
    {
        $this->strict();
        config()->set('scrubber.secret_manager.providers.typo', ['enabled' => false]);
        $this->healthyEntries();
        $handler = $this->scrubbedLogChannel();

        Log::info(self::GOOD_1);

        $this->assertSame(['**redacted**'], array_map(fn ($record) => $record->message, $handler->getRecords()));
    }

    public function test_an_unregistered_provider_name_is_reported_without_control_characters(): void
    {
        $this->strict();
        config()->set('scrubber.secret_manager.providers', ["ty\x1b[31mpo\n" => ['enabled' => true]]);

        $e = $this->captureFailure(fn () => app(RegexRepository::class));

        $this->assertSame('Scrubber: failed to load secrets from provider ty?[31mpo?: provider is not registered', $e->getMessage());
        $this->assertSafeException($e);
    }

    // --- SecretLoader: per-entry policy -------------------------------------

    public function test_continue_mode_registers_the_healthy_entries_around_one_that_is_not_a_secret(): void
    {
        $this->continueOnFailure();
        $this->entriesWithABadOne();
        $handler = $this->scrubbedLogChannel();

        Log::info(self::GOOD_1.' '.self::GOOD_2);

        $messages = array_map(fn ($record) => $record->message, $handler->getRecords());
        $this->assertSame([
            'Scrubber: failed to load entry 2 from provider stub: not a Secret (string)',
            '**redacted** **redacted**',
        ], $messages);
        $this->assertRecordsSafe($handler->getRecords());
    }

    public function test_continue_mode_registers_the_healthy_entries_around_one_that_cannot_be_decrypted(): void
    {
        $this->continueOnFailure();
        $this->entriesWithAnUndecryptableOne();
        $handler = $this->scrubbedLogChannel();

        Log::info(self::GOOD_1.' '.self::GOOD_2);

        $messages = array_map(fn ($record) => $record->message, $handler->getRecords());
        $this->assertSame([
            'Scrubber: failed to load entry 2 from provider stub: '.DecryptException::class,
            '**redacted** **redacted**',
        ], $messages);
        $this->assertRecordsSafe($handler->getRecords());
    }

    public function test_strict_mode_fails_safely_on_a_bad_entry_and_recovers_on_retry(): void
    {
        $this->strict();
        $this->entriesWithABadOne();
        $handler = $this->scrubbedLogChannel();

        // Initial failure.
        $e = $this->captureFailure(fn () => Log::info(self::LOGGED.' '.self::GOOD_1));
        $this->assertSame('Scrubber: failed to load entry 2 from provider stub: not a Secret (string)', $e->getMessage());
        $this->assertSame('stub', $e->getProvider());
        $this->assertSame('entry 2', $e->getSubject());
        $this->assertNull($e->getPrevious());
        $this->assertSafeException($e);

        // No repository holding only the first entry was left behind: inside
        // the retry window every use keeps failing, without asking again.
        $this->travel(10)->seconds();
        $retry = $this->captureFailure(fn () => Scrubber::processMessage(self::GOOD_1));
        $this->assertSame(1, StubSecretProvider::$calls);
        $this->assertSafeException($retry);

        // Recovery once the window has passed.
        $this->healthyEntries();
        $this->travel(21)->seconds();

        Log::info(self::GOOD_1.' '.self::GOOD_2);

        $this->assertSame(2, StubSecretProvider::$calls);
        $this->assertSame(['**redacted** **redacted**'], array_map(fn ($record) => $record->message, $handler->getRecords()));
    }

    public function test_strict_mode_fails_safely_on_an_entry_that_cannot_be_decrypted(): void
    {
        $this->strict();
        $this->entriesWithAnUndecryptableOne();

        $e = $this->captureFailure(fn () => app(RegexRepository::class));

        $this->assertSame('Scrubber: failed to load entry 2 from provider stub: '.DecryptException::class, $e->getMessage());
        $this->assertNull($e->getPrevious());
        $this->assertSafeException($e);
    }

    public function test_strict_provider_failure_keeps_the_upstream_message_out(): void
    {
        $this->strict();
        StubSecretProvider::$entries = fn () => throw new RuntimeException('password='.self::UPSTREAM);

        $e = $this->captureFailure(fn () => app(RegexRepository::class));

        $this->assertSame('Scrubber: failed to load secrets from provider stub: '.RuntimeException::class, $e->getMessage());
        $this->assertNull($e->getPrevious());
        $this->assertSafeException($e);
    }

    // --- Retry window --------------------------------------------------------

    public function test_the_retry_window_failure_carries_the_safe_diagnostic_of_the_first(): void
    {
        $this->strict();
        $this->entriesWithABadOne();
        $this->scrubbedLogChannel();

        // The first failure's trace holds this content as a frame argument.
        $this->captureFailure(fn () => Log::info(self::LOGGED));
        $this->travel(10)->seconds();

        $e = $this->captureFailure(fn () => Log::info('harmless'));

        $this->assertSame(
            'Scrubber: secrets failed to load 10s ago (failed to load entry 2 from provider stub: not a Secret (string)); the provider is retried after 30s',
            $e->getMessage()
        );
        // Rebuilt from metadata for this call, never the first request's object.
        $previous = $e->getPrevious();
        $this->assertInstanceOf(SecretProviderException::class, $previous);
        $this->assertSame('stub', $previous->getProvider());
        $this->assertSame('entry 2', $previous->getSubject());
        $this->assertSame('not a Secret (string)', $previous->getCategory());
        $this->assertNull($previous->getPrevious());
        $this->assertSafeException($e);
    }

    public function test_depth_failures_keep_their_metadata_through_the_retry_window_without_field_text(): void
    {
        $this->strict();
        config()->set('scrubber.secret_manager.providers.stub.enabled', false);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', true);

        $data = [self::FIELD => 'unloaded-'.self::UPSTREAM];
        for ($depth = 0; $depth < SecretValueExtractor::MAX_DEPTH; $depth++) {
            $data = [self::FIELD."\n".$depth => $data];
        }
        $this->createGitlabClientMock([
            new Response(200, [], json_encode([['key' => 'bundle', 'value' => json_encode($data)]], JSON_THROW_ON_ERROR)),
        ]);

        $first = $this->captureFailure(fn () => app(RegexRepository::class));
        $this->travel(5)->seconds();
        $retry = $this->captureFailure(fn () => app(RegexRepository::class));

        foreach ([$first, $retry->getPrevious()] as $diagnostic) {
            $this->assertInstanceOf(SecretDepthLimitException::class, $diagnostic);
            $this->assertSame(
                "Scrubber: secret 'bundle' from provider gitlab exceeds the maximum nesting depth of 10; deeper values were not loaded",
                $diagnostic->getMessage()
            );
            $this->assertSame('bundle', $diagnostic->path);
            $this->assertSame(10, $diagnostic->maxDepth);
            $this->assertSame('gitlab', $diagnostic->getProvider());
            $this->assertNull($diagnostic->getPrevious());
        }
        $this->assertStringContainsString("(secret 'bundle' from provider gitlab exceeds the maximum nesting depth of 10", $retry->getMessage());
        $this->assertSafeException($first);
        $this->assertSafeException($retry);
    }

    // --- Held warnings during nested logging ---------------------------------

    public function test_held_warnings_are_delivered_once_scrubbed_after_nested_logging(): void
    {
        $this->continueOnFailure();
        StubSecretProvider::$entries = function () {
            // Something the provider calls logs while secrets load.
            Log::info('nested '.self::GOOD_1);

            return [new Secret('first', self::GOOD_1), self::BAD_ENTRY, new Secret('second', self::GOOD_2)];
        };
        // Every record carries a secret, as Laravel Context data can.
        SecretExtraProcessor::$value = self::GOOD_2;
        $handler = $this->scrubbedLogChannel(processors: [SecretExtraProcessor::class]);

        Log::info('hello');
        Log::info('again');

        $records = $handler->getRecords();
        $this->assertSame([
            '**redacted**',
            'Scrubber: failed to load entry 2 from provider stub: not a Secret (string)',
            'hello',
            'again',
        ], array_map(fn ($record) => $record->message, $records));
        // The nested record is redacted whole (see ScrubberService::scan()),
        // and every later one is scrubbed with the secrets that loaded.
        foreach (array_slice($records, 1) as $record) {
            $this->assertSame('**redacted**', $record->extra['api_key'], $record->message);
        }
        $this->assertRecordsSafe($records);
    }

    // --- Leafless documents through the loader (carried from Task 3) --------

    private function gitlabValues(array $values): void
    {
        config()->set('scrubber.secret_manager.providers.stub.enabled', false);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', true);
        $this->createGitlabClientMock([
            new Response(200, [], json_encode(array_map(
                fn ($key, $value) => ['key' => $key, 'value' => $value],
                array_keys($values),
                $values
            ), JSON_THROW_ON_ERROR)),
        ]);
    }

    public function test_empty_json_containers_register_no_pattern_even_at_min_length_zero(): void
    {
        config()->set('scrubber.secret_manager.min_length', 0);
        $this->gitlabValues(['EMPTY_OBJECT' => " {} \n", 'EMPTY_ARRAY' => "\t[ ] "]);

        $secrets = app(RegexRepository::class)->getRegexCollection()
            ->filter(fn ($pattern, $key) => str_starts_with($key, 'secret::'));

        $this->assertCount(0, $secrets);
        $this->assertSame('{} [] { } [ ]', Scrubber::processMessage('{} [] { } [ ]'));
    }

    public function test_a_non_empty_leafless_document_registers_its_whole_document_pattern(): void
    {
        foreach ([0, 4] as $minLength) {
            config()->set('scrubber.secret_manager.min_length', $minLength);
            $this->gitlabValues(['FLAGS' => '{"enabled":true}']);
            $this->rebuildRepository();

            $secrets = app(RegexRepository::class)->getRegexCollection()
                ->filter(fn ($pattern, $key) => str_starts_with($key, 'secret::'));

            $this->assertSame(['secret::FLAGS'], $secrets->keys()->all(), "min_length {$minLength}");
            $this->assertSame('flags: **redacted**', Scrubber::processMessage('flags: {"enabled":true}'), "min_length {$minLength}");
        }
    }
}
