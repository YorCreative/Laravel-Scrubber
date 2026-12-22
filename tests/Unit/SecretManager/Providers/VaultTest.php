<?php

namespace YorCreative\Scrubber\Tests\Unit\SecretManager\Providers;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Providers\Vault;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('Vault')]
#[Group('Unit')]
class VaultTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.keys', ['*']);
        config()->set('scrubber.secret_manager.providers.vault.host', 'http://127.0.0.1:8200');
        config()->set('scrubber.secret_manager.providers.vault.token', 'test-token');
        config()->set('scrubber.secret_manager.providers.vault.engine', 'secret');
        config()->set('scrubber.secret_manager.providers.vault.version', 2);
    }

    public function test_it_can_load_secrets_from_vault()
    {
        $mockClient = Mockery::mock(VaultClient::class);
        $mockClient->shouldReceive('listSecrets')
            ->with('')
            ->once()
            ->andReturn(['api-key', 'db-password']);

        $mockClient->shouldReceive('getSecret')
            ->with('api-key')
            ->once()
            ->andReturn(['value' => 'sk_live_abc123']);

        $mockClient->shouldReceive('getSecret')
            ->with('db-password')
            ->once()
            ->andReturn(['password' => 'super_secret']);

        $this->instance(VaultClient::class, $mockClient);

        $secrets = Vault::getAllSecrets();

        $this->assertInstanceOf(Collection::class, $secrets);
        $this->assertCount(2, $secrets);
        $this->assertInstanceOf(Secret::class, $secrets->first());
    }

    public function test_it_handles_nested_directories()
    {
        $mockClient = Mockery::mock(VaultClient::class);

        // First level - includes a directory
        $mockClient->shouldReceive('listSecrets')
            ->with('')
            ->once()
            ->andReturn(['api-key', 'nested/']);

        // The api-key secret
        $mockClient->shouldReceive('getSecret')
            ->with('api-key')
            ->once()
            ->andReturn(['value' => 'api_value']);

        // List the nested directory
        $mockClient->shouldReceive('listSecrets')
            ->with('nested')
            ->once()
            ->andReturn(['inner-secret']);

        // The nested secret
        $mockClient->shouldReceive('getSecret')
            ->with('nested/inner-secret')
            ->once()
            ->andReturn(['value' => 'inner_value']);

        $this->instance(VaultClient::class, $mockClient);

        $secrets = Vault::getAllSecrets();

        $this->assertCount(2, $secrets);

        $keys = $secrets->map(fn ($s) => $s->getKey())->toArray();
        $this->assertContains('api-key.value', $keys);
        $this->assertContains('nested/inner-secret.value', $keys);
    }

    public function test_it_handles_numeric_values()
    {
        $mockClient = Mockery::mock(VaultClient::class);
        $mockClient->shouldReceive('listSecrets')
            ->with('')
            ->once()
            ->andReturn(['config']);

        $mockClient->shouldReceive('getSecret')
            ->with('config')
            ->once()
            ->andReturn([
                'port' => 5432,
                'timeout' => 30.5,
            ]);

        $this->instance(VaultClient::class, $mockClient);

        $secrets = Vault::getAllSecrets();

        $this->assertCount(2, $secrets);

        $keys = $secrets->map(fn ($s) => $s->getKey())->toArray();
        $this->assertContains('config.port', $keys);
        $this->assertContains('config.timeout', $keys);
    }

    public function test_it_skips_boolean_and_null_values()
    {
        $mockClient = Mockery::mock(VaultClient::class);
        $mockClient->shouldReceive('listSecrets')
            ->with('')
            ->once()
            ->andReturn(['config']);

        $mockClient->shouldReceive('getSecret')
            ->with('config')
            ->once()
            ->andReturn([
                'enabled' => true,
                'disabled' => false,
                'empty' => null,
                'valid' => 'keep_this',
            ]);

        $this->instance(VaultClient::class, $mockClient);

        $secrets = Vault::getAllSecrets();

        $this->assertCount(1, $secrets);
        $this->assertEquals('config.valid', $secrets->first()->getKey());
    }

    public function test_it_can_load_specific_secrets()
    {
        config()->set('scrubber.secret_manager.providers.vault.keys', ['specific-key']);

        $mockClient = Mockery::mock(VaultClient::class);
        $mockClient->shouldReceive('getSecret')
            ->with('specific-key')
            ->once()
            ->andReturn(['value' => 'specific_value']);

        $this->instance(VaultClient::class, $mockClient);

        $secrets = Vault::getAllSecrets();

        $this->assertCount(1, $secrets);
    }

    public function test_it_can_get_specific_secret()
    {
        $mockClient = Mockery::mock(VaultClient::class);
        $mockClient->shouldReceive('getSecret')
            ->with('my-secret')
            ->once()
            ->andReturn(['password' => 'secret_password_123']);

        $this->instance(VaultClient::class, $mockClient);

        $secret = Vault::getSpecificSecret('my-secret');

        $this->assertInstanceOf(Secret::class, $secret);
        $this->assertEquals('my-secret.password', $secret->getKey());
        $this->assertEquals('secret_password_123', Secret::decrypt($secret->getVariable()));
    }

    public function test_it_continues_on_individual_secret_failures()
    {
        Log::spy();

        $mockClient = Mockery::mock(VaultClient::class);
        $mockClient->shouldReceive('listSecrets')
            ->with('')
            ->once()
            ->andReturn(['good-secret', 'bad-secret']);

        $mockClient->shouldReceive('getSecret')
            ->with('good-secret')
            ->once()
            ->andReturn(['value' => 'good_value']);

        $mockClient->shouldReceive('getSecret')
            ->with('bad-secret')
            ->once()
            ->andThrow(new \Exception('Access denied'));

        $this->instance(VaultClient::class, $mockClient);

        $secrets = Vault::getAllSecrets();

        // Should have 1 secret (the good one), not crash
        $this->assertCount(1, $secrets);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message) => str_contains($message, "secret 'bad-secret' from provider vault") && str_contains($message, 'Exception') && ! str_contains($message, 'Access denied')
        );
    }

    public function test_it_warns_and_continues_on_explicit_key_failures()
    {
        Log::spy();
        config()->set('scrubber.secret_manager.providers.vault.keys', ['good-secret', 'bad-secret']);
        $mockClient = Mockery::mock(VaultClient::class);
        $mockClient->shouldReceive('getSecret')->with('good-secret')->andReturn(['value' => 'good_value']);
        $mockClient->shouldReceive('getSecret')->with('bad-secret')->andThrow(new \Exception('Access denied'));
        $this->instance(VaultClient::class, $mockClient);

        $this->assertCount(1, Vault::getAllSecrets());
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message) => str_contains($message, "secret 'bad-secret' from provider vault") && str_contains($message, 'Exception') && ! str_contains($message, 'Access denied')
        );
    }

    public function test_it_respects_max_recursion_depth()
    {
        $mockClient = Mockery::mock(VaultClient::class);

        // Create a deeply nested structure (11 levels to exceed MAX_RECURSION_DEPTH of 10)
        for ($i = 0; $i <= 10; $i++) {
            $path = $i === 0 ? '' : str_repeat('level/', $i);
            $path = rtrim($path, '/');
            $mockClient->shouldReceive('listSecrets')
                ->with($path)
                ->andReturn(['level/']);
        }

        $this->instance(VaultClient::class, $mockClient);

        // Should not throw or hang, should just stop at depth 10
        $secrets = Vault::getAllSecrets();

        $this->assertInstanceOf(Collection::class, $secrets);
    }

    /**
     * A secret at the top level, then directories nested one level past the
     * listing depth limit.
     */
    private function mockTooDeepDirectories(): void
    {
        $mockClient = Mockery::mock(VaultClient::class);

        $mockClient->shouldReceive('listSecrets')->with('')->andReturn(['top', 'level/']);
        $mockClient->shouldReceive('getSecret')->with('top')->andReturn(['value' => 'top_value']);

        for ($i = 1; $i < 10; $i++) {
            $mockClient->shouldReceive('listSecrets')
                ->with(rtrim(str_repeat('level/', $i), '/'))
                ->andReturn(['level/']);
        }

        $this->instance(VaultClient::class, $mockClient);
    }

    public function test_strict_mode_fails_when_directories_exceed_the_maximum_depth()
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->mockTooDeepDirectories();

        $this->expectException(SecretProviderException::class);
        $this->expectExceptionMessage('exceeds the maximum directory depth of 10');

        Vault::getAllSecrets();
    }

    public function test_continue_mode_warns_when_directories_exceed_the_maximum_depth()
    {
        Log::spy();
        $this->mockTooDeepDirectories();

        $secrets = Vault::getAllSecrets();

        $this->assertCount(1, $secrets);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message) => str_contains($message, "'".rtrim(str_repeat('level/', 10), '/')."'")
                && str_contains($message, 'maximum directory depth of 10')
        );
    }

    public function test_strict_mode_does_not_swallow_a_nested_failure_when_a_secret_shares_the_directory_name()
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);

        $mockClient = Mockery::mock(VaultClient::class);
        $mockClient->shouldReceive('listSecrets')->with('')->andReturn(['app', 'app/']);
        $mockClient->shouldReceive('getSecret')->with('app')->andReturn(['key' => 'app_value']);
        $mockClient->shouldReceive('listSecrets')->with('app')->andReturn(['db']);
        $mockClient->shouldReceive('getSecret')->with('app/db')->andThrow(new \Exception('Access denied'));
        $this->instance(VaultClient::class, $mockClient);

        $this->expectException(SecretProviderException::class);
        $this->expectExceptionMessage("Scrubber: failed to retrieve secret 'app/db' from provider vault");

        Vault::getAllSecrets();
    }

    /**
     * Wire a real VaultClient to canned HTTP bodies, then scrub through the
     * repository built from whatever the provider loaded.
     */
    protected function scrubWithVaultBodies(int $kvVersion, array $bodies, string $text, array $keys = ['app']): string
    {
        config()->set('scrubber.secret_manager.providers.vault.version', $kvVersion);
        config()->set('scrubber.secret_manager.providers.vault.keys', $keys);
        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);

        $this->instance(VaultClient::class, new VaultClient(new Client([
            'handler' => new MockHandler(array_map(fn ($body) => new Response(200, [], $body), $bodies)),
            'base_uri' => 'http://127.0.0.1:8200',
        ])));
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);

        return Scrubber::processMessage($text);
    }

    public static function kvVersions(): array
    {
        return [
            'kv v1' => [1, fn (string $fields) => '{"data":'.$fields.'}'],
            'kv v2' => [2, fn (string $fields) => '{"data":{"data":'.$fields.',"metadata":{"version":1}}}'],
        ];
    }

    #[DataProvider('kvVersions')]
    public function test_a_large_integer_field_is_redacted_by_its_exact_digits(int $version, Closure $envelope): void
    {
        $out = $this->scrubWithVaultBodies(
            $version,
            [$envelope('{"id":12345678901234567890123}')],
            'id=12345678901234567890123'
        );

        $this->assertSame('id='.config('scrubber.redaction'), $out);
    }

    #[DataProvider('kvVersions')]
    public function test_vault_supplies_decoded_fields_so_escapes_are_redacted_as_decoded_text(int $version, Closure $envelope): void
    {
        $out = $this->scrubWithVaultBodies(
            $version,
            [$envelope('{"password":"p\u00e4ss\/word"}')],
            'login päss/word and raw p\\u00e4ss'
        );

        $this->assertStringNotContainsString('päss/word', $out);
        $this->assertStringContainsString('raw p\\u00e4ss', $out);
    }

    #[DataProvider('kvVersions')]
    public function test_a_leafless_field_set_loads_nothing_from_vault(int $version, Closure $envelope): void
    {
        $text = 'enabled true {"enabled":true}';

        $this->assertSame($text, $this->scrubWithVaultBodies($version, [$envelope('{"enabled":true}')], $text));
    }
}
