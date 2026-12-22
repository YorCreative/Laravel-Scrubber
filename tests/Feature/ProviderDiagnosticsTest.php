<?php

namespace YorCreative\Scrubber\Tests\Feature;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Clients\GitLabClient;
use YorCreative\Scrubber\Clients\GoogleSecretManagerClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\ScrubberServiceProvider;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\SecretLoader;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Real clients over canned HTTP answers: an answer that is not what the API
 * documents is a failure under the configured policy, never "no secrets".
 */
#[Group('Feature')]
class ProviderDiagnosticsTest extends TestCase
{
    private function use(string $provider, array $keys, array $responses, bool $strict): void
    {
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.continue_on_failure', ! $strict);
        foreach (['gitlab', 'aws', 'vault', 'azure', 'google'] as $name) {
            config()->set("scrubber.secret_manager.providers.{$name}.enabled", $name === $provider);
        }
        config()->set("scrubber.secret_manager.providers.{$provider}.keys", $keys);
        config()->set('scrubber.secret_manager.providers.vault.token', 't');
        config()->set('scrubber.secret_manager.providers.azure.access_token', 't');
        config()->set('scrubber.secret_manager.providers.azure.vault_url', 'https://v.vault.azure.net');
        config()->set('scrubber.secret_manager.providers.google.access_token', 't');
        config()->set('scrubber.secret_manager.providers.google.project_id', 'p');

        $class = ['vault' => VaultClient::class, 'azure' => AzureKeyVaultClient::class, 'google' => GoogleSecretManagerClient::class][$provider];
        $this->instance($class, new $class(new Client(['handler' => HandlerStack::create(new MockHandler($responses))])));
        app()->forgetInstance(RegexRepository::class);
    }

    public static function unusableAnswers(): array
    {
        $list = 'failed to list secrets';
        $read = "failed to retrieve secret 'db'";
        $error = '{"error":{"code":"x","message":"upstream-sentinel"}}';

        return [
            'vault list, empty object' => ['vault', ['*'], '{}', $list],
            'vault list, errors' => ['vault', ['*'], '{"errors":["upstream-sentinel"]}', $list],
            'vault list, keys not a list' => ['vault', ['*'], '{"data":{"keys":"upstream-sentinel"}}', $list],
            'vault list, scalar' => ['vault', ['*'], '"upstream-sentinel"', $list],
            'vault read, empty object' => ['vault', ['db'], '{}', $read],
            'vault read, null data' => ['vault', ['db'], '{"data":{"data":null}}', $read],
            'azure list, error' => ['azure', ['*'], $error, $list],
            'azure read, error' => ['azure', ['db'], $error, $read],
            'google list, error' => ['google', ['*'], $error, $list],
            'google list, scalar' => ['google', ['*'], '"upstream-sentinel"', $list],
            'google read, error' => ['google', ['db'], $error, $read],
            'google read, not base64' => ['google', ['db'], '{"payload":{"data":"!!!!"}}', $read],
        ];
    }

    #[DataProvider('unusableAnswers')]
    public function test_strict_mode_fails_on_an_unusable_answer(string $provider, array $keys, string $body, string $what): void
    {
        $this->use($provider, $keys, [new Response(200, [], $body)], strict: true);

        try {
            app(RegexRepository::class);
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertSame("Scrubber: {$what} from provider {$provider}: unexpected response", $e->getMessage());
            $this->assertStringNotContainsString('upstream-sentinel', (string) $e);
        }
    }

    #[DataProvider('unusableAnswers')]
    public function test_continue_mode_warns_about_an_unusable_answer(string $provider, array $keys, string $body, string $what): void
    {
        $this->use($provider, $keys, [new Response(200, [], $body)], strict: false);
        Log::shouldReceive('warning')->once()->with("Scrubber: {$what} from provider {$provider}: unexpected response");

        app(RegexRepository::class);
    }

    public function test_an_empty_google_project_is_not_a_failure(): void
    {
        // The API leaves an empty list out of its answer.
        $this->use('google', ['*'], [new Response(200, [], '{}')], strict: true);

        $this->assertInstanceOf(RegexRepository::class, app(RegexRepository::class));
    }

    public function test_an_empty_google_secret_is_not_a_failure(): void
    {
        $this->use('google', ['db'], [new Response(200, [], '{"name":"projects/p/secrets/db/versions/1","payload":{"dataCrc32c":"0"}}')], strict: true);

        $this->assertInstanceOf(RegexRepository::class, app(RegexRepository::class));
    }

    public static function causes(): array
    {
        return [
            'denied' => [new Response(403, [], 'upstream-sentinel'), 'GuzzleHttp\Exception\ClientException (HTTP 403)'],
            'down' => [new Response(503, [], 'upstream-sentinel'), 'GuzzleHttp\Exception\ServerException (HTTP 503)'],
            'not JSON' => [new Response(200, [], 'upstream-sentinel'), 'invalid JSON response'],
        ];
    }

    #[DataProvider('causes')]
    public function test_a_diagnostic_tells_the_causes_of_a_failure_apart(Response $response, string $category): void
    {
        foreach (['vault', 'azure', 'google'] as $provider) {
            $response->getBody()->rewind();
            $this->use($provider, ['*'], [$response], strict: true);

            try {
                app(RegexRepository::class);
                $this->fail('Expected a SecretProviderException.');
            } catch (SecretProviderException $e) {
                $this->assertSame("Scrubber: failed to list secrets from provider {$provider}: {$category}", $e->getMessage());
            }

            SecretLoader::resetBackoff();
        }
    }

    public function test_missing_credentials_are_named_as_the_cause(): void
    {
        foreach (['azure' => AzureKeyVaultClient::class, 'google' => GoogleSecretManagerClient::class] as $provider => $class) {
            $this->use($provider, ['*'], [], strict: true);
            config()->set("scrubber.secret_manager.providers.{$provider}.access_token", '');
            config()->set("scrubber.secret_manager.providers.{$provider}.tenant_id", null);
            app()->forgetInstance($class);
            app()->bind($class, fn () => new $class);

            try {
                app(RegexRepository::class);
                $this->fail('Expected a SecretProviderException.');
            } catch (SecretProviderException $e) {
                $this->assertSame("Scrubber: failed to load secrets from provider {$provider}: authentication not configured", $e->getMessage());
            }

            SecretLoader::resetBackoff();
        }
    }

    public function test_the_same_warning_is_logged_once_an_hour(): void
    {
        $build = function () {
            $this->use('vault', ['gone', 'db'], [new Response(404), new Response(200, [], '{"data":{"data":{"p":"vault-value-77"}}}')], strict: false);

            $this->assertSame('**redacted**', Scrubber::processMessage('vault-value-77'));
        };
        $messages = [];
        Log::shouldReceive('warning')->andReturnUsing(function (string $m) use (&$messages) {
            $messages[] = $m;
        });

        $build();
        $build();
        $this->assertCount(1, $messages, implode("\n", $messages));

        $this->travel(61)->minutes();
        $build();
        $this->assertCount(2, $messages);
    }

    public function test_a_secret_stored_with_a_trailing_newline_is_redacted_without_it(): void
    {
        $this->use('vault', ['db'], [new Response(200, [], json_encode(['data' => ['data' => ['p' => "hunter2pass\r\n", 'blank' => "\n"]]]))], strict: true);

        $this->assertSame('login with **redacted** failed', Scrubber::processMessage('login with hunter2pass failed'));
        $this->assertSame("**redacted**\r\nnext", Scrubber::processMessage("hunter2pass\r\nnext"));
    }

    /**
     * Listed, but with no value to read: normal states, not failures.
     */
    public static function listedWithoutAValue(): array
    {
        $good = base64_encode('live-value-77');

        return [
            'vault, soft-deleted' => ['vault', [
                new Response(200, [], '{"data":{"keys":["old","live"]}}'),
                new Response(404, [], '{"data":{"data":null,"metadata":{"deletion_time":"2026-01-01T00:00:00Z","destroyed":false,"version":1}}}'),
                new Response(200, [], '{"data":{"data":{"p":"live-value-77"}}}'),
            ]],
            'azure, disabled' => ['azure', [
                new Response(200, [], '{"value":[{"id":"https://v.vault.azure.net/secrets/old","attributes":{"enabled":false}},{"id":"https://v.vault.azure.net/secrets/live","attributes":{"enabled":true}}]}'),
                new Response(200, [], '{"value":"live-value-77","id":"https://v.vault.azure.net/secrets/live/1"}'),
            ]],
            'google, latest version disabled' => ['google', [
                new Response(200, [], '{"secrets":[{"name":"projects/p/secrets/old"},{"name":"projects/p/secrets/live"}]}'),
                new Response(400, [], '{"error":{"code":400,"status":"FAILED_PRECONDITION","message":"upstream-sentinel"}}'),
                new Response(200, [], '{"payload":{"data":"'.$good.'"}}'),
            ]],
            'google, no version' => ['google', [
                new Response(200, [], '{"secrets":[{"name":"projects/p/secrets/old"},{"name":"projects/p/secrets/live"}]}'),
                new Response(404, [], '{"error":{"code":404,"status":"NOT_FOUND","message":"upstream-sentinel"}}'),
                new Response(200, [], '{"payload":{"data":"'.$good.'"}}'),
            ]],
        ];
    }

    #[DataProvider('listedWithoutAValue')]
    public function test_a_listed_secret_without_a_current_version_is_skipped_quietly(string $provider, array $responses): void
    {
        foreach ([true, false] as $strict) {
            foreach ($responses as $response) {
                $response->getBody()->rewind();
            }
            $this->use($provider, ['*'], $responses, $strict);
            Log::shouldReceive('warning')->never();

            $this->assertSame('**redacted**', Scrubber::processMessage('live-value-77'));
        }
    }

    public function test_a_configured_key_without_a_current_version_is_a_failure(): void
    {
        $answers = [
            'vault' => new Response(404, [], '{"data":{"data":null,"metadata":{"version":1}}}'),
            'google' => new Response(404, [], '{"error":{"code":404}}'),
        ];

        foreach ($answers as $provider => $answer) {
            $this->use($provider, ['old'], [$answer], strict: true);

            try {
                app(RegexRepository::class);
                $this->fail('Expected a SecretProviderException.');
            } catch (SecretProviderException $e) {
                $this->assertSame("Scrubber: failed to retrieve secret 'old' from provider {$provider}: no current version", $e->getMessage());
            }

            SecretLoader::resetBackoff();
        }
    }

    public function test_a_missing_vault_secret_is_still_a_failure(): void
    {
        $this->use('vault', ['*'], [new Response(200, [], '{"data":{"keys":["a"]}}'), new Response(404, [], '{"errors":[]}')], strict: true);

        $this->expectExceptionMessage('ClientException (HTTP 404)');

        app(RegexRepository::class);
    }

    public static function endlessListings(): array
    {
        return [
            'azure' => ['azure', '{"value":[],"nextLink":"https://v.vault.azure.net/secrets?api-version=7.4&page=2"}'],
            'google' => ['google', '{"secrets":[],"nextPageToken":"again"}'],
        ];
    }

    #[DataProvider('endlessListings')]
    public function test_a_listing_that_repeats_a_page_does_not_hang(string $provider, string $page): void
    {
        $this->use($provider, ['*'], array_map(fn () => new Response(200, [], $page), range(1, 20)), strict: true);

        $this->expectExceptionMessage("Scrubber: failed to list secrets from provider {$provider}: repeated page");

        app(RegexRepository::class);
    }

    /**
     * What `php artisan key:generate` writes, which the shipped config reads.
     */
    public function test_secrets_load_with_the_key_laravel_generates(): void
    {
        foreach (['AES-256-CBC' => 32, 'AES-128-CBC' => 16] as $cipher => $bytes) {
            config()->set('scrubber.secret_manager.key', 'base64:'.base64_encode(random_bytes($bytes)));
            config()->set('scrubber.secret_manager.cipher', $cipher);
            $this->use('vault', ['db'], [new Response(200, [], '{"data":{"data":{"p":"hunter2zebra"}}}')], strict: true);

            $this->assertSame('pw is **redacted**', Scrubber::processMessage('pw is hunter2zebra'));
        }
    }

    public static function unusableKeys(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'too short' => ['key-sentinel'],
            'too short once decoded' => ['base64:'.base64_encode('key-sentinel')],
            'not base64' => ['base64:key-sentinel!!'],
        ];
    }

    #[DataProvider('unusableKeys')]
    public function test_an_unusable_encryption_key_is_named_as_the_cause(#[\SensitiveParameter] ?string $key): void
    {
        config()->set('scrubber.secret_manager.key', $key);
        $this->use('vault', ['db'], [new Response(200, [], '{"data":{"data":{"p":"hunter2zebra"}}}')], strict: true);

        try {
            app(RegexRepository::class);
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertStringEndsWith(': invalid encryption key', $e->getMessage());
            $this->assertStringNotContainsString('key-sentinel', (string) $e);
        }
    }

    /**
     * Secrets load inside the first log call, which must not wait forever.
     */
    public function test_every_http_client_has_a_timeout(): void
    {
        foreach (['gitlab', 'vault', 'azure', 'google'] as $provider) {
            config()->set("scrubber.secret_manager.providers.{$provider}.enabled", true);
        }
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.token', 't');
        config()->set('scrubber.secret_manager.providers.azure.access_token', 't');
        config()->set('scrubber.secret_manager.providers.google.access_token', 't');
        config()->set('scrubber.secret_manager.providers.google.project_id', 'p');
        config()->set('scrubber.secret_manager.providers.gitlab.project_id', '1');
        config()->set('scrubber.secret_manager.providers.azure.vault_url', 'https://v.vault.azure.net');
        app()->forgetInstance(GitLabClient::class);
        (new ScrubberServiceProvider(app()))->boot();

        foreach ([GitLabClient::class => 'client', VaultClient::class => 'httpClient', AzureKeyVaultClient::class => 'httpClient', GoogleSecretManagerClient::class => 'httpClient'] as $class => $property) {
            $client = app($class);
            $config = (new \ReflectionProperty($client, $property))->getValue($client)->getConfig();

            $this->assertSame([30, 10], [$config['timeout'] ?? null, $config['connect_timeout'] ?? null], $class);
        }
    }

    /**
     * Their access tokens expire, and a queue worker outlives them.
     */
    public function test_clients_that_hold_an_access_token_last_one_request_or_job(): void
    {
        config()->set('scrubber.secret_manager.enabled', true);
        foreach (['azure' => AzureKeyVaultClient::class, 'google' => GoogleSecretManagerClient::class] as $provider => $class) {
            config()->set("scrubber.secret_manager.providers.{$provider}", ['enabled' => true, 'access_token' => 't', 'project_id' => 'p', 'vault_url' => 'https://v.example']);
            (new ScrubberServiceProvider(app()))->boot();

            $client = app($class);
            $this->assertSame($client, app($class));

            app()->forgetScopedInstances();
            $this->assertNotSame($client, app($class));
        }
    }

    public static function missingSettings(): array
    {
        return [
            'vault token' => ['vault', 'token', 'authentication not configured'],
            'google project' => ['google', 'project_id', 'project not configured'],
            'azure vault' => ['azure', 'vault_url', 'vault URL not configured'],
            'gitlab project' => ['gitlab', 'project_id', 'project not configured'],
        ];
    }

    #[DataProvider('missingSettings')]
    public function test_a_missing_setting_is_named_as_the_cause(string $provider, string $setting, string $expected): void
    {
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        foreach (['gitlab', 'aws', 'vault', 'azure', 'google'] as $other) {
            config()->set("scrubber.secret_manager.providers.{$other}.enabled", $other === $provider);
        }
        config()->set("scrubber.secret_manager.providers.{$provider}.access_token", 't');
        config()->set("scrubber.secret_manager.providers.{$provider}.{$setting}", null);
        (new ScrubberServiceProvider(app()))->boot();
        app()->forgetScopedInstances();
        app()->forgetInstance(GitLabClient::class);

        $this->expectException(SecretProviderException::class);
        $this->expectExceptionMessageMatches('/provider '.$provider.': '.$expected.'$/');

        app(RegexRepository::class);
    }

    /**
     * Laravel reports an exception by logging it, which in strict mode throws
     * again: without this line nothing would say why every log call fails.
     */
    public function test_a_strict_failure_is_written_to_the_error_log(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'scrubber-strict-');
        $previous = ini_set('error_log', $file);

        try {
            config()->set('scrubber.secret_manager.retry_after', 0);
            $down = fn () => new Response(500, [], 'body-sentinel');
            $up = new Response(200, [], '{"data":{"data":{"p":"hunter2zebra"}}}');
            $this->use('vault', ['db'], [$down(), $up, $down(), $down()], strict: true);

            foreach ([0, null, 0, 61] as $seconds) {
                if ($seconds === null) {
                    app(RegexRepository::class);
                    app()->forgetScopedInstances();

                    continue;
                }

                $this->travel($seconds)->seconds();

                try {
                    app(RegexRepository::class);
                    $this->fail('Expected a SecretProviderException.');
                } catch (SecretProviderException) {
                }
            }

            $lines = array_filter(explode("\n", (string) file_get_contents($file)));
            $this->assertCount(2, $lines, 'Once a minute, however often it fails and recovers.');
            $this->assertStringContainsString("[laravel-scrubber] Scrubber: failed to retrieve secret 'db' from provider vault: ", $lines[0]);
            $this->assertStringNotContainsString('sentinel', implode($lines));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($file);
        }
    }
}
