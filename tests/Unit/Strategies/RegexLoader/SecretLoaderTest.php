<?php

namespace YorCreative\Scrubber\Tests\Unit\Strategies\RegexLoader;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Clients\GitLabClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\RegexCollection\GoogleApi;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Strategies\RegexLoader\LoaderInterface;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\Fixtures\SecretExtraProcessor;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('RegexLoader')]
#[Group('Unit')]
class SecretLoaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', true);
    }

    protected function rebuildRepository(): void
    {
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);
    }

    public function test_strict_mode_fails_repository_construction(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->createGitlabClientMock([new Response(500)]);
        $this->rebuildRepository();

        $this->expectException(SecretProviderException::class);

        app(RegexRepository::class);
    }

    public function test_continue_mode_logs_without_recursing_during_repository_construction(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        $handler = $this->scrubbedLogChannel();
        $this->createGitlabClientMock([new Response(500)]);
        $this->rebuildRepository();

        Log::info('hello');

        $messages = array_map(fn ($record) => $record->message, $handler->getRecords());

        $this->assertCount(2, $messages, 'Records: '.json_encode($messages));
        $this->assertStringStartsWith('Scrubber: failed to retrieve secrets from provider gitlab: ', $messages[0]);
        $this->assertSame('hello', $messages[1]);
    }

    public function test_strict_failure_after_a_warning_does_not_leave_a_secretless_repository(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set('scrubber.secret_manager.providers.vault.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.keys', ['app', 'broken']);

        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('getSecret')->with('app')->andReturnUsing(function () {
            // Logging mid-load re-enters the scrubber while the repository is
            // being built.
            Log::warning('fetched app');

            return ['v' => 'vault-secret-AAAA1111'];
        });
        $vault->shouldReceive('getSecret')->with('broken')->andThrow(new \Exception('denied'));
        $this->instance(VaultClient::class, $vault);

        $handler = $this->scrubbedLogChannel();
        $this->rebuildRepository();

        try {
            Log::info('first');
            $this->fail('Expected the strict failure on first use.');
        } catch (SecretProviderException) {
        }

        try {
            Log::info('second vault-secret-AAAA1111');
        } catch (SecretProviderException) {
            // Throwing again is acceptable; emitting the plaintext is not.
        }

        $this->assertStringNotContainsString(
            'vault-secret-AAAA1111',
            json_encode(array_map(fn ($record) => $record->toArray(), $handler->getRecords()))
        );
    }

    public function test_strict_mode_throws_for_array_content_after_a_single_provider_call(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set('scrubber.secret_manager.providers.vault.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.keys', ['broken']);

        $calls = 0;
        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('getSecret')->with('broken')->andReturnUsing(function () use (&$calls) {
            $calls++;
            throw new \Exception('denied');
        });
        $this->instance(VaultClient::class, $vault);
        $this->rebuildRepository();

        try {
            Scrubber::processMessage(['a' => 'x', 'b' => ['c' => 'y']]);
            $this->fail('Expected strict mode to throw for array content.');
        } catch (SecretProviderException) {
        }

        $this->assertSame(1, $calls);
    }

    public function test_same_name_secrets_from_different_providers_are_all_redacted(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set('scrubber.secret_manager.providers.azure.enabled', true);
        config()->set('scrubber.secret_manager.providers.azure.keys', ['app']);
        config()->set('scrubber.secret_manager.providers.vault.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.keys', ['app']);

        $azure = Mockery::mock(AzureKeyVaultClient::class);
        $azure->shouldReceive('getSecretValue')->with('app')->andReturn([
            'name' => 'app',
            'value' => '{"token":"azure-token-1111"}',
        ]);
        $this->instance(AzureKeyVaultClient::class, $azure);

        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('getSecret')->with('app')->andReturn(['token' => 'vault-token-2222']);
        $this->instance(VaultClient::class, $vault);

        $this->rebuildRepository();

        $this->assertSame(
            '**redacted** **redacted**',
            Scrubber::processMessage('azure-token-1111 vault-token-2222')
        );

        $collection = app(RegexRepository::class)->getRegexCollection();
        $this->assertTrue($collection->has('secret::app.token'));
        $this->assertTrue($collection->has('secret::app.token#2'));
    }

    public function test_duplicate_keys_within_one_provider_are_all_redacted(): void
    {
        $this->createGitlabClientMock([
            new Response(200, [], json_encode([
                ['variable_type' => 'env_var', 'key' => 'API_TOKEN', 'value' => 'prod-token-3333', 'environment_scope' => 'production'],
                ['variable_type' => 'env_var', 'key' => 'API_TOKEN', 'value' => 'stage-token-4444', 'environment_scope' => 'staging'],
            ])),
        ]);
        $this->rebuildRepository();

        $this->assertSame(
            '**redacted** **redacted**',
            Scrubber::processMessage('prod-token-3333 stage-token-4444')
        );
    }

    public function test_secret_named_like_a_builtin_pattern_does_not_replace_it(): void
    {
        $this->createGitlabClientMock([
            new Response(200, [], json_encode([
                ['variable_type' => 'env_var', 'key' => 'google_api', 'value' => 'not-a-google-key-5555', 'environment_scope' => '*'],
            ])),
        ]);
        $this->rebuildRepository();

        $builtin = app(RegexRepository::class)->getRegexCollection()->get('google_api');

        // A plain boolean: an anonymous class name contains a NUL byte, and
        // PHPUnit aborts without a report when it tries to print one.
        $this->assertTrue($builtin instanceof GoogleApi, 'The built-in google_api pattern was replaced by a secret.');
        $this->assertSame('**redacted**', Scrubber::processMessage($builtin->getTestableString()));
        $this->assertSame('**redacted**', Scrubber::processMessage('not-a-google-key-5555'));
    }

    private function gitlabVariables(array $values): void
    {
        $this->createGitlabClientMock([
            new Response(200, [], json_encode(array_map(
                fn ($key, $value) => ['variable_type' => 'env_var', 'key' => $key, 'value' => $value, 'environment_scope' => '*'],
                array_keys($values),
                $values
            ))),
        ]);
        $this->rebuildRepository();
    }

    public function test_an_empty_secret_value_is_not_loaded_as_a_pattern(): void
    {
        $this->gitlabVariables(['EMPTY' => '', 'API_TOKEN' => 'token-6666']);

        $this->assertSame('hello **redacted**', Scrubber::processMessage('hello token-6666'));
    }

    public function test_a_gitlab_variable_without_a_value_does_not_drop_the_others(): void
    {
        $this->gitlabVariables(['HIDDEN' => null, 'API_TOKEN' => 'token-8888']);

        $this->assertSame('hello **redacted**', Scrubber::processMessage('hello token-8888'));
    }

    public function test_a_json_gitlab_variable_is_flattened_into_its_fields(): void
    {
        $this->gitlabVariables(['DB' => json_encode(['user' => 'svc-user-1', 'password' => 'gl-json-pass-7777'])]);

        $this->assertSame('password=**redacted**', Scrubber::processMessage('password=gl-json-pass-7777'));
    }

    public function test_an_explicit_json_gitlab_key_is_flattened_into_its_fields(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['DB']);
        $this->createGitlabClientMock([
            new Response(200, [], json_encode(['key' => 'DB', 'value' => json_encode(['password' => 'gl-json-pass-8888'])])),
        ]);
        $this->rebuildRepository();

        $this->assertSame('password=**redacted**', Scrubber::processMessage('password=gl-json-pass-8888'));
    }

    public function test_an_explicit_gitlab_key_without_a_value_is_not_a_strict_failure(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['HIDDEN']);
        $this->createGitlabClientMock([
            new Response(200, [], json_encode(['key' => 'HIDDEN', 'value' => null])),
        ]);
        $this->rebuildRepository();

        $this->assertSame('hello', Scrubber::processMessage('hello'));
    }

    public function test_a_whitespace_only_secret_value_is_not_loaded(): void
    {
        $this->gitlabVariables(['SPACE' => ' ', 'API_TOKEN' => 'token-5555']);

        $this->assertSame('a b **redacted**', Scrubber::processMessage('a b token-5555'));
    }

    public function test_values_shorter_than_min_length_are_not_loaded(): void
    {
        config()->set('scrubber.secret_manager.min_length', 5);
        $this->gitlabVariables(['ENV' => 'dev', 'PORT' => '3', 'API_TOKEN' => 'token-7777']);

        $this->assertSame('dev 3 **redacted**', Scrubber::processMessage('dev 3 token-7777'));
    }

    private function gitlabResponses(array $responses): MockHandler
    {
        $handler = new MockHandler($responses);
        $this->instance(GitLabClient::class, new GitLabClient(new Client(['handler' => $handler])));
        $this->rebuildRepository();

        return $handler;
    }

    private function assertRepositoryFails(): void
    {
        try {
            app(RegexRepository::class);
            $this->fail('Building the repository did not fail.');
        } catch (SecretProviderException) {
            $this->addToAssertionCount(1);
        }
    }

    private function tokenResponse(): Response
    {
        return new Response(200, [], json_encode([
            ['variable_type' => 'env_var', 'key' => 'API_TOKEN', 'value' => 'token-9999', 'environment_scope' => '*'],
        ]));
    }

    public function test_strict_mode_does_not_call_the_provider_again_within_retry_after(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $gitlab = $this->gitlabResponses([new Response(500), $this->tokenResponse()]);

        $this->assertRepositoryFails();
        $this->travel(29)->seconds();
        $this->assertRepositoryFails();

        $this->assertCount(1, $gitlab, 'The provider was called again inside the retry window.');
    }

    public function test_the_backoff_outlives_the_loader_strategy(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $gitlab = $this->gitlabResponses([new Response(500), $this->tokenResponse()]);

        $this->assertRepositoryFails();
        // Octane resolves singletons per request unless they are warmed, so
        // the next request builds a new strategy and a new loader.
        $this->rebuildRepository();
        $this->assertRepositoryFails();

        $this->assertCount(1, $gitlab, 'The provider was called again inside the retry window.');
    }

    public function test_strict_mode_retries_once_retry_after_has_passed(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->gitlabResponses([new Response(500), $this->tokenResponse()]);

        $this->assertRepositoryFails();
        $this->travel(31)->seconds();

        $this->assertSame('**redacted**', Scrubber::processMessage('token-9999'));
    }

    public function test_the_backoff_exception_does_not_carry_the_first_failures_trace(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->scrubbedLogChannel();
        $this->gitlabResponses([new Response(500), $this->tokenResponse()]);

        try {
            // The argument of every frame of the first failure's trace.
            Log::info('sk-live-abc123');
            $this->fail('Expected the strict failure on first use.');
        } catch (SecretProviderException) {
        }

        $this->travel(10)->seconds();

        try {
            Log::info('harmless');
            $this->fail('Expected the backoff to keep failing closed.');
        } catch (SecretProviderException $e) {
            // The first request's exception object -- its trace holds the
            // arguments of that request's frames -- must not be chained into
            // one raised for a later request in a long-lived worker. Its safe
            // diagnostic is rebuilt for this call instead.
            $this->assertStringContainsString('(failed to retrieve secrets from provider gitlab: ', $e->getMessage());
            $previous = $e->getPrevious();
            $this->assertInstanceOf(SecretProviderException::class, $previous);
            $this->assertSame('gitlab', $previous->getProvider());
            $this->assertNull($previous->getPrevious());
            $this->assertStringNotContainsString('sk-live-abc123', (string) $e);
        }
    }

    public function test_warnings_held_by_a_failed_build_are_not_logged_by_a_later_build(): void
    {
        // An unknown provider warns while secrets load, so the warning is held.
        // No real provider: the GitLab mock holds one response, and this test
        // builds twice.
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set('scrubber.secret_manager.providers.typo', ['enabled' => true]);
        $handler = $this->scrubbedLogChannel();
        $this->rebuildRepository();

        // A loader after SecretLoader fails, so the build never completes and
        // the held warning is never flushed.
        app(RegexLoaderStrategy::class)->setLoader(new class implements LoaderInterface
        {
            public function canLoad(): bool
            {
                return true;
            }

            public function load(Collection &$regexCollection): void
            {
                throw new RuntimeException('config loader failed');
            }
        });

        try {
            app(RegexRepository::class);
            $this->fail('Expected the build to fail.');
        } catch (RuntimeException) {
        }

        // The next request has nothing to warn about.
        config()->set('scrubber.secret_manager.providers.typo', ['enabled' => false]);
        $this->rebuildRepository();

        Log::info('hello');

        $this->assertSame(['hello'], array_map(fn ($record) => $record->message, $handler->getRecords()));
    }

    public function test_a_record_logged_while_secrets_load_does_not_build_a_nested_repository(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set('scrubber.secret_manager.providers.vault.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.keys', ['app']);

        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('getSecret')->with('app')->andReturnUsing(function () {
            // Array content: the array path resolves the repository itself.
            Log::info('fetching app', ['request' => 'provider-request']);

            return ['v' => 'vault-secret-DDDD4444'];
        });
        $this->instance(VaultClient::class, $vault);

        $this->scrubbedLogChannel();
        $this->rebuildRepository();

        $builds = 0;
        $this->app->resolving(RegexRepository::class, function () use (&$builds) {
            $builds++;
        });

        Log::info('hello');

        $this->assertSame(1, $builds, 'The repository was built again while secrets were loading.');
    }

    public function test_retry_after_is_configurable(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set('scrubber.secret_manager.retry_after', 0);
        $this->gitlabResponses([new Response(500), $this->tokenResponse()]);

        $this->assertRepositoryFails();

        $this->assertSame('**redacted**', Scrubber::processMessage('token-9999'));
    }

    public function test_short_gitlab_values_are_redacted_by_default(): void
    {
        $this->gitlabVariables(['ENV' => 'dev', 'PIN' => '0', 'FLAG' => 'abc', 'CODE' => 'abcd', 'API_TOKEN' => 'token-7777']);

        $this->assertSame('**redacted** **redacted** **redacted** **redacted** **redacted**', Scrubber::processMessage('dev 0 abc abcd token-7777'));
    }

    public function test_a_raw_zero_secret_is_loaded_when_min_length_is_zero(): void
    {
        config()->set('scrubber.secret_manager.min_length', 0);
        $this->gitlabVariables(['PIN' => '0']);

        $this->assertSame('pin **redacted**', Scrubber::processMessage('pin 0'));
    }

    public function test_a_structured_zero_secret_is_loaded_when_min_length_is_zero(): void
    {
        config()->set('scrubber.secret_manager.min_length', 0);
        $this->gitlabVariables(['DB' => json_encode(['pin' => '0'])]);

        $this->assertSame('pin **redacted**', Scrubber::processMessage('pin 0'));
    }

    public function test_a_raw_zero_secret_is_skipped_below_min_length(): void
    {
        config()->set('scrubber.secret_manager.min_length', 2);
        $this->gitlabVariables(['PIN' => '0', 'API_TOKEN' => 'token-4444']);

        $this->assertSame('pin 0 **redacted**', Scrubber::processMessage('pin 0 token-4444'));
    }

    public function test_a_structured_zero_secret_is_skipped_below_min_length(): void
    {
        config()->set('scrubber.secret_manager.min_length', 2);
        $this->gitlabVariables(['DB' => json_encode(['pin' => '0', 'password' => 'token-3333'])]);

        $this->assertSame('pin 0 **redacted**', Scrubber::processMessage('pin 0 token-3333'));
    }

    public function test_a_zero_secret_is_redacted_from_a_log_message(): void
    {
        config()->set('scrubber.secret_manager.min_length', 0);
        $handler = $this->scrubbedLogChannel();
        $this->gitlabVariables(['PIN' => '0']);

        Log::info('0');

        $this->assertSame('**redacted**', $handler->getRecords()[0]->message);
    }

    public function test_a_diagnostic_logged_while_secrets_load_is_scrubbed_with_them(): void
    {
        // In strict mode an unknown provider fails loading instead.
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        config()->set('scrubber.secret_manager.providers.typo', ['enabled' => true]);
        // Every record carries the secret, as Laravel Context data can.
        SecretExtraProcessor::$value = 'token-2121';
        $handler = $this->scrubbedLogChannel(processors: [SecretExtraProcessor::class]);
        $this->gitlabVariables(['API_TOKEN' => 'token-2121']);

        Log::info('hello');

        $records = $handler->getRecords();
        $this->assertCount(2, $records);
        $this->assertSame('Scrubber: failed to load secrets from provider typo: provider is not registered', $records[0]->message);
        $this->assertSame('hello', $records[1]->message);
        foreach ($records as $record) {
            $this->assertSame('**redacted**', $record->extra['api_key'], $record->message);
        }
    }

    public function test_a_record_logged_by_other_code_while_secrets_load_is_redacted_in_full(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set('scrubber.secret_manager.providers.vault.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.keys', ['app']);

        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('getSecret')->with('app')->andReturnUsing(function () {
            Log::info('fetching app');

            return ['v' => 'vault-secret-CCCC3333'];
        });
        $this->instance(VaultClient::class, $vault);

        SecretExtraProcessor::$value = 'vault-secret-CCCC3333';
        $handler = $this->scrubbedLogChannel(processors: [SecretExtraProcessor::class]);
        $this->rebuildRepository();

        Log::info('hello');

        $records = $handler->getRecords();
        $this->assertCount(2, $records);
        $this->assertSame('**redacted**', $records[0]->message);
        $this->assertSame('hello', $records[1]->message);
        foreach ($records as $record) {
            $this->assertStringNotContainsString('vault-secret-CCCC3333', json_encode($record->toArray()));
        }
    }
}
