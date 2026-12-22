<?php

namespace YorCreative\Scrubber\Tests\Feature;

use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Clients\GoogleSecretManagerClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\SecretManager\Providers\AwsSecretsManager;
use YorCreative\Scrubber\SecretManager\Providers\AzureKeyVault;
use YorCreative\Scrubber\SecretManager\Providers\GoogleSecretManager;
use YorCreative\Scrubber\SecretManager\Providers\Vault;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Each item a provider discovers is its own failure boundary: an item that
 * cannot be identified or read follows the strict/continue policy without
 * losing the items around it, and a Vault directory that cannot be listed is
 * incomplete discovery, never mistaken for a secret. Every sentinel is a
 * harmless string that must never reach an exception or a warning.
 */
class ProviderFailureBoundaryTest extends TestCase
{
    private const UPSTREAM = 'upstream-body-sentinel-5b6a';

    private const ROW = 'raw-row-sentinel-8e2f';

    private const GOOD_1 = 'good-secret-1a2b';

    private const GOOD_2 = 'good-secret-3c4d';

    /** @var string[] */
    private array $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        foreach (['aws', 'azure', 'google', 'vault'] as $provider) {
            config()->set("scrubber.secret_manager.providers.{$provider}.keys", ['*']);
        }

        $this->warnings = [];
        Log::shouldReceive('warning')->andReturnUsing(function (string $message) {
            $this->warnings[] = $message;
        });
    }

    private function strict(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function listingProviders(): array
    {
        return ['aws' => ['aws'], 'azure' => ['azure'], 'google' => ['google']];
    }

    /**
     * @return array{0: class-string, 1: class-string, 2: string}
     */
    private static function wiring(string $provider): array
    {
        return match ($provider) {
            'aws' => [AwsSecretsManagerClient::class, AwsSecretsManager::class, 'Name'],
            'azure' => [AzureKeyVaultClient::class, AzureKeyVault::class, 'name'],
            'google' => [GoogleSecretManagerClient::class, GoogleSecretManager::class, 'name'],
        };
    }

    /**
     * A listing row as the provider's client returns it.
     */
    private static function listed(string $provider, string $name): array
    {
        return match ($provider) {
            'aws' => ['Name' => $name, 'ARN' => "arn:aws:secretsmanager:us-east-1:1:secret:{$name}"],
            'azure' => ['name' => $name, 'id' => "https://v.vault.azure.net/secrets/{$name}"],
            'google' => ['name' => $name, 'fullName' => "projects/p/secrets/{$name}"],
        };
    }

    /**
     * good-one, $middle, good-two, with good-one and good-two readable.
     */
    private function mockListing(string $provider, mixed $middle): Mockery\MockInterface
    {
        [$clientClass] = self::wiring($provider);
        $client = Mockery::mock($clientClass);
        $client->shouldReceive('listSecrets')->atLeast()->once()->andReturn([
            self::listed($provider, 'good-one'),
            $middle,
            self::listed($provider, 'good-two'),
        ]);
        $client->shouldReceive('getSecretValue')->with('good-one')->andReturn(['name' => 'good-one', 'value' => self::GOOD_1]);
        $client->shouldReceive('getSecretValue')->with('good-two')->andReturn(['name' => 'good-two', 'value' => self::GOOD_2]);
        $this->instance($clientClass, $client);

        return $client;
    }

    private function load(string $provider): array
    {
        [, $providerClass] = self::wiring($provider);

        return $providerClass::getAllSecrets()
            ->mapWithKeys(fn (Secret $secret) => [$secret->getKey() => Secret::decrypt($secret->getVariable())])
            ->all();
    }

    private function assertSafe(string $text): void
    {
        foreach ([self::UPSTREAM, self::ROW] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $text);
        }
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F\x7F]/', $text);
    }

    private function assertSafeException(SecretProviderException $e): void
    {
        $this->assertTrue($e->isDescribed());
        $this->assertNull($e->getPrevious());
        $this->assertSafe($e->getMessage());
        $this->assertSafe((string) $e);
    }

    /**
     * @return array<string, array{0: string, 1: callable(string): mixed}>
     */
    public static function invalidMetadata(): array
    {
        $rows = [
            'not an array' => fn (string $id) => self::ROW."\n\x1b",
            'no identifier' => fn (string $id) => ['Description' => self::ROW],
            'empty identifier' => fn (string $id) => [$id => '', 'Description' => self::ROW],
            'identifier not a string' => fn (string $id) => [$id => [self::ROW]],
            'null identifier' => fn (string $id) => [$id => null, 'ARN' => null],
        ];

        $cases = [];
        foreach (array_keys(self::listingProviders()) as $provider) {
            foreach ($rows as $label => $row) {
                $cases["{$provider}, {$label}"] = [$provider, $row];
            }
        }

        return $cases;
    }

    #[DataProvider('invalidMetadata')]
    public function test_continue_mode_skips_invalid_metadata_and_keeps_both_neighbours(string $provider, callable $row): void
    {
        $this->mockListing($provider, $row(self::wiring($provider)[2]));

        $this->assertSame(['good-one' => self::GOOD_1, 'good-two' => self::GOOD_2], $this->load($provider));
        $this->assertSame(["Scrubber: failed to list entry 2 from provider {$provider}: invalid secret metadata"], $this->warnings);
    }

    #[DataProvider('invalidMetadata')]
    public function test_strict_mode_fails_on_invalid_metadata_without_reflecting_the_row(string $provider, callable $row): void
    {
        $this->strict();
        $this->mockListing($provider, $row(self::wiring($provider)[2]));

        try {
            $this->load($provider);
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertSame("Scrubber: failed to list entry 2 from provider {$provider}: invalid secret metadata", $e->getMessage());
            $this->assertSame('entry 2', $e->getSubject());
            $this->assertSame($provider, $e->getProvider());
            $this->assertSafeException($e);
        }
    }

    public function test_aws_falls_back_to_the_arn_when_the_name_is_unusable(): void
    {
        $arn = 'arn:aws:secretsmanager:us-east-1:1:secret:by-arn';
        $client = $this->mockListing('aws', ['Name' => '', 'ARN' => $arn]);
        $client->shouldReceive('getSecretValue')->with($arn)->andReturn(['name' => 'by-arn', 'value' => 'by-arn-value-77']);

        $this->assertSame(['good-one' => self::GOOD_1, 'by-arn' => 'by-arn-value-77', 'good-two' => self::GOOD_2], $this->load('aws'));
        $this->assertSame([], $this->warnings);
    }

    #[DataProvider('listingProviders')]
    public function test_continue_mode_keeps_both_neighbours_of_a_failed_read(string $provider): void
    {
        $client = $this->mockListing($provider, self::listed($provider, "bad\nsecret"));
        $client->shouldReceive('getSecretValue')->with("bad\nsecret")->andThrow(new RuntimeException(self::UPSTREAM));

        $this->assertSame(['good-one' => self::GOOD_1, 'good-two' => self::GOOD_2], $this->load($provider));
        $this->assertSame(["Scrubber: failed to retrieve secret 'bad?secret' from provider {$provider}: RuntimeException"], $this->warnings);
    }

    #[DataProvider('listingProviders')]
    public function test_strict_mode_reports_a_failed_read_safely(string $provider): void
    {
        $this->strict();
        $client = $this->mockListing($provider, self::listed($provider, 'bad-secret'));
        // As the clients do: the upstream text in the message and the chain.
        $client->shouldReceive('getSecretValue')->with('bad-secret')
            ->andThrow(new SecretProviderException('Failed: '.self::UPSTREAM, 0, new RuntimeException(self::UPSTREAM)));

        try {
            $this->load($provider);
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertSame("Scrubber: failed to retrieve secret 'bad-secret' from provider {$provider}: RuntimeException", $e->getMessage());
            $this->assertSafeException($e);
        }
    }

    /**
     * @return array<string, array{0: string, 1: array}>
     */
    public static function unusableResponses(): array
    {
        $responses = [
            'value not a string' => ['name' => 'bad-secret', 'value' => [self::ROW]],
            'value missing' => ['name' => 'bad-secret'],
            'name not a string' => ['name' => [self::ROW], 'value' => self::ROW],
            'name empty' => ['name' => '', 'value' => self::ROW],
        ];

        $cases = [];
        foreach (array_keys(self::listingProviders()) as $provider) {
            foreach ($responses as $label => $response) {
                $cases["{$provider}, {$label}"] = [$provider, $response];
            }
        }

        return $cases;
    }

    #[DataProvider('unusableResponses')]
    public function test_an_unusable_response_is_a_failed_read(string $provider, array $response): void
    {
        $client = $this->mockListing($provider, self::listed($provider, 'bad-secret'));
        $client->shouldReceive('getSecretValue')->with('bad-secret')->andReturn($response);

        $this->assertSame(['good-one' => self::GOOD_1, 'good-two' => self::GOOD_2], $this->load($provider));
        $this->assertSame(["Scrubber: failed to retrieve secret 'bad-secret' from provider {$provider}: unexpected response"], $this->warnings);

        $this->warnings = [];
        $this->strict();

        try {
            $this->load($provider);
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertSame("Scrubber: failed to retrieve secret 'bad-secret' from provider {$provider}: unexpected response", $e->getMessage());
            $this->assertSafeException($e);
        }
    }

    #[DataProvider('listingProviders')]
    public function test_a_failed_listing_is_reported_safely(string $provider): void
    {
        [$clientClass] = self::wiring($provider);
        $client = Mockery::mock($clientClass);
        $client->shouldReceive('listSecrets')->once()
            ->andThrow(new SecretProviderException('Failed to list: '.self::UPSTREAM, 0, new RuntimeException(self::UPSTREAM)));
        $this->instance($clientClass, $client);

        try {
            $this->load($provider);
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertSame("Scrubber: failed to list secrets from provider {$provider}: RuntimeException", $e->getMessage());
            $this->assertSafeException($e);
        }
    }

    // ==================== Vault traversal ====================

    private function vault(): Mockery\MockInterface
    {
        $client = Mockery::mock(VaultClient::class);
        $this->instance(VaultClient::class, $client);

        return $client;
    }

    private function failingList(Mockery\MockInterface $client, string $path): void
    {
        $client->shouldReceive('listSecrets')->with($path)->once()
            ->andThrow(new SecretProviderException('Failed to list Vault secrets: '.self::UPSTREAM, 0, new RuntimeException(self::UPSTREAM)));
    }

    private function loadVault(): array
    {
        return Vault::getAllSecrets()
            ->mapWithKeys(fn (Secret $secret) => [$secret->getKey() => Secret::decrypt($secret->getVariable())])
            ->all();
    }

    public function test_strict_mode_fails_when_a_listed_directory_cannot_be_listed(): void
    {
        $this->strict();
        $client = $this->vault();
        $client->shouldReceive('listSecrets')->with('')->andReturn(['app/']);
        $this->failingList($client, 'app');
        // A directory is never read back as a secret.
        $client->shouldNotReceive('getSecret');

        try {
            $this->loadVault();
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertSame("Scrubber: failed to list directory 'app/' from provider vault: RuntimeException", $e->getMessage());
            $this->assertSame("directory 'app/'", $e->getSubject());
            $this->assertSafeException($e);
        }
    }

    public function test_continue_mode_names_the_incomplete_directory_and_keeps_its_siblings(): void
    {
        $client = $this->vault();
        $client->shouldReceive('listSecrets')->with('')->andReturn(['alpha', 'app/', 'zeta']);
        $client->shouldReceive('getSecret')->with('alpha')->once()->andReturn(['token' => self::GOOD_1]);
        $client->shouldReceive('getSecret')->with('zeta')->once()->andReturn(['token' => self::GOOD_2]);
        $this->failingList($client, 'app');
        $client->shouldNotReceive('getSecret')->with('app');

        $this->assertSame(['alpha.token' => self::GOOD_1, 'zeta.token' => self::GOOD_2], $this->loadVault());
        $this->assertSame(["Scrubber: failed to list directory 'app/' from provider vault: RuntimeException"], $this->warnings);
        $this->assertSafe(implode("\n", $this->warnings));
    }

    /**
     * Vault lists a secret "app" and a directory "app/" side by side. Reading
     * the secret says nothing about what is below the directory.
     */
    public function test_a_secret_beside_an_unlistable_directory_does_not_hide_the_failure(): void
    {
        $client = $this->vault();
        $client->shouldReceive('listSecrets')->with('')->andReturn(['app', 'app/', 'zeta']);
        $client->shouldReceive('getSecret')->with('app')->once()->andReturn(['token' => 'app-value-3e1f']);
        $client->shouldReceive('getSecret')->with('zeta')->once()->andReturn(['token' => self::GOOD_2]);
        $this->failingList($client, 'app');

        $this->assertSame(['app.token' => 'app-value-3e1f', 'zeta.token' => self::GOOD_2], $this->loadVault());
        $this->assertSame(["Scrubber: failed to list directory 'app/' from provider vault: RuntimeException"], $this->warnings);
    }

    public function test_strict_mode_fails_on_an_unlistable_directory_beside_a_readable_secret(): void
    {
        $this->strict();
        $client = $this->vault();
        $client->shouldReceive('listSecrets')->with('')->andReturn(['app', 'app/']);
        $client->shouldReceive('getSecret')->with('app')->andReturn(['token' => 'app-value-3e1f']);
        $this->failingList($client, 'app');

        $this->expectException(SecretProviderException::class);
        $this->expectExceptionMessage("Scrubber: failed to list directory 'app/' from provider vault");

        $this->loadVault();
    }

    public function test_a_nested_unlistable_directory_keeps_the_rest_of_its_parent(): void
    {
        $client = $this->vault();
        $client->shouldReceive('listSecrets')->with('')->andReturn(['outer/']);
        $client->shouldReceive('listSecrets')->with('outer')->andReturn(['inner/', 'kept']);
        $client->shouldReceive('getSecret')->with('outer/kept')->once()->andReturn(['token' => self::GOOD_1]);
        $this->failingList($client, 'outer/inner');
        $client->shouldNotReceive('getSecret')->with('outer/inner');

        $this->assertSame(['outer/kept.token' => self::GOOD_1], $this->loadVault());
        $this->assertSame(["Scrubber: failed to list directory 'outer/inner/' from provider vault: RuntimeException"], $this->warnings);
    }

    public function test_an_unlistable_directory_is_named_without_control_characters(): void
    {
        $client = $this->vault();
        $client->shouldReceive('listSecrets')->with('')->andReturn(["ap\x1bp\n/"]);
        $this->failingList($client, "ap\x1bp\n");

        $this->assertSame([], $this->loadVault());
        $this->assertSame(["Scrubber: failed to list directory 'ap?p?/' from provider vault: RuntimeException"], $this->warnings);
    }

    public function test_continue_mode_skips_invalid_listing_entries_and_keeps_their_neighbours(): void
    {
        $client = $this->vault();
        $client->shouldReceive('listSecrets')->with('')->andReturn(['alpha', [self::ROW], '', 'dir/']);
        $client->shouldReceive('listSecrets')->with('dir')->andReturn(['/', 'zeta']);
        $client->shouldReceive('getSecret')->with('alpha')->once()->andReturn(['token' => self::GOOD_1]);
        $client->shouldReceive('getSecret')->with('dir/zeta')->once()->andReturn(['token' => self::GOOD_2]);

        $this->assertSame(['alpha.token' => self::GOOD_1, 'dir/zeta.token' => self::GOOD_2], $this->loadVault());
        $this->assertSame([
            'Scrubber: failed to list entry 2 from provider vault: invalid secret metadata',
            'Scrubber: failed to list entry 3 from provider vault: invalid secret metadata',
            "Scrubber: failed to list entry 1 of directory 'dir/' from provider vault: invalid secret metadata",
        ], $this->warnings);
        $this->assertSafe(implode("\n", $this->warnings));
    }

    public function test_strict_mode_fails_on_an_invalid_listing_entry(): void
    {
        $this->strict();
        $client = $this->vault();
        $client->shouldReceive('listSecrets')->with('')->andReturn(['alpha', [self::ROW]]);
        $client->shouldReceive('getSecret')->with('alpha')->andReturn(['token' => self::GOOD_1]);

        try {
            $this->loadVault();
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertSame('Scrubber: failed to list entry 2 from provider vault: invalid secret metadata', $e->getMessage());
            $this->assertSafeException($e);
        }
    }
}
