<?php

namespace YorCreative\Scrubber\Tests\Unit\SecretManager;

use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Clients\GoogleSecretManagerClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\SecretManager\Providers\GoogleSecretManager;
use YorCreative\Scrubber\SecretManager\Providers\Vault;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretManager;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('SecretManager')]
#[Group('Unit')]
class SecretManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scrubber.secret_manager.enabled', true);
    }

    private function keysOf($secrets): array
    {
        return $secrets->map(fn (Secret $s) => $s->getKey())->values()->all();
    }

    private function mockVaultWithMiddleKeyFailing(): void
    {
        config()->set('scrubber.secret_manager.providers.vault.keys', ['a', 'b', 'c']);

        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('getSecret')->with('a')->andReturn(['v' => 'value-a-1111']);
        $vault->shouldReceive('getSecret')->with('b')->andThrow(new \Exception('denied'));
        $vault->shouldReceive('getSecret')->with('c')->andReturn(['v' => 'value-c-3333']);
        $this->instance(VaultClient::class, $vault);
    }

    public function test_explicit_vault_key_includes_every_field(): void
    {
        config()->set('scrubber.secret_manager.providers.vault.keys', ['db']);

        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('getSecret')->with('db')->andReturn([
            'username' => 'app_user',
            'password' => 'Pa55-w0rd!',
        ]);
        $this->instance(VaultClient::class, $vault);

        $secrets = SecretManager::getSecrets(Vault::class);

        $this->assertSame(['db.username', 'db.password'], $this->keysOf($secrets));
        $this->assertSame('Pa55-w0rd!', Secret::decrypt($secrets[1]->getVariable()));
    }

    public function test_explicit_and_wildcard_selection_yield_identical_leaves(): void
    {
        $google = Mockery::mock(GoogleSecretManagerClient::class);
        $google->shouldReceive('listSecrets')->andReturn([['name' => 'cfg']]);
        $google->shouldReceive('getSecretValue')->with('cfg')->andReturn([
            'name' => 'cfg',
            'value' => '{"a":"1111","b":{"c":"2222"}}',
        ]);
        $this->instance(GoogleSecretManagerClient::class, $google);

        config()->set('scrubber.secret_manager.providers.google.keys', ['cfg']);
        $explicit = $this->keysOf(SecretManager::getSecrets(GoogleSecretManager::class));

        config()->set('scrubber.secret_manager.providers.google.keys', ['*']);
        $wildcard = $this->keysOf(SecretManager::getSecrets(GoogleSecretManager::class));

        sort($explicit);
        sort($wildcard);

        $this->assertSame(['cfg', 'cfg.a', 'cfg.b.c'], $explicit);
        $this->assertSame($wildcard, $explicit);
    }

    public function test_explicit_key_failure_midway_continue_mode_keeps_the_rest(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        Log::spy();
        $this->mockVaultWithMiddleKeyFailing();

        $secrets = SecretManager::getSecrets(Vault::class);

        $this->assertSame(['a.v', 'c.v'], $this->keysOf($secrets));
        Log::shouldHaveReceived('warning')->once()
            ->with("Scrubber: failed to retrieve secret 'b' from provider vault: Exception");
    }

    public function test_explicit_key_failure_midway_strict_mode_throws_without_values(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->mockVaultWithMiddleKeyFailing();

        try {
            SecretManager::getSecrets(Vault::class);
            $this->fail('Expected a SecretProviderException in strict mode.');
        } catch (SecretProviderException $e) {
            $this->assertStringContainsString("'b'", $e->getMessage());
            $this->assertStringNotContainsString('value-a-1111', $e->getMessage());
            $this->assertStringNotContainsString('value-c-3333', $e->getMessage());
        }
    }
}
