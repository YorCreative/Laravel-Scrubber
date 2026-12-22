<?php

namespace YorCreative\Scrubber\Tests\Feature;

use Illuminate\Support\Collection;
use LogicException;
use Mockery;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Clients\GoogleSecretManagerClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Providers\AwsSecretsManager;
use YorCreative\Scrubber\SecretManager\Providers\AzureKeyVault;
use YorCreative\Scrubber\SecretManager\Providers\GoogleSecretManager;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretManager;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\Fixtures\LegacySecretProvider;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * The provider extension points that shipped in v3.10.0 keep working: a
 * third-party provider written against the original two-method interface,
 * the optional per-key capability (selected only when it can actually be
 * called), and the protected addSecretsFromValue() hook of the AWS, Azure and
 * Google providers.
 */
#[Group('Feature')]
class ProviderContractTest extends TestCase
{
    private array $originalProviders;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        foreach (array_keys(SecretService::$providers) as $provider) {
            config()->set("scrubber.secret_manager.providers.{$provider}.enabled", false);
        }

        $this->originalProviders = SecretService::$providers;
        LegacySecretProvider::reset();
        HookProbe::$values = [];

        // Warnings go to an untapped channel, so logging one never builds
        // the repository again.
        $this->log = $this->scrubbedLogChannel(taps: []);
        $this->rebuildRepository();
    }

    protected function tearDown(): void
    {
        SecretService::$providers = $this->originalProviders;
        LegacySecretProvider::reset();
        HookProbe::$values = [];

        parent::tearDown();
    }

    private function rebuildRepository(): void
    {
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);
    }

    /**
     * Register $class under $key, enabled, with the given configured keys.
     */
    private function register(string $key, string $class, array $keys): void
    {
        SecretService::$providers[$key] = $class;
        config()->set("scrubber.secret_manager.providers.{$key}", ['enabled' => true, 'keys' => $keys]);
    }

    /**
     * @return array<string, string> secret key => plaintext
     */
    private static function plain(Collection $secrets): array
    {
        return $secrets->mapWithKeys(fn (Secret $secret) => [$secret->getKey() => Secret::decrypt($secret->getVariable())])->all();
    }

    /**
     * @return string[]
     */
    private function warnings(): array
    {
        return array_map(fn ($record) => $record->message, $this->log->getRecords());
    }

    // --- A provider implementing only the original two methods ------------

    public function test_a_two_method_provider_loads_every_secret_with_a_wildcard(): void
    {
        LegacySecretProvider::$keys = ['alpha', 'beta'];
        $this->register('legacy', LegacySecretProvider::class, ['*']);

        $this->assertSame(
            '**redacted** and **redacted**',
            Scrubber::processMessage('legacy-alpha-value and legacy-beta-value')
        );
        $this->assertSame(1, LegacySecretProvider::$allCalls);
        $this->assertSame([], $this->warnings());
    }

    public function test_a_two_method_provider_reads_configured_keys_with_get_specific_secret(): void
    {
        $this->register('legacy', LegacySecretProvider::class, ['alpha', 'beta']);

        $this->assertSame(
            '**redacted** and **redacted**',
            Scrubber::processMessage('legacy-alpha-value and legacy-beta-value')
        );
        $this->assertSame(['alpha', 'beta'], LegacySecretProvider::$specificCalls);
        $this->assertSame(0, LegacySecretProvider::$allCalls);
        $this->assertSame([], $this->warnings());
    }

    public function test_a_two_method_provider_key_that_fails_is_warned_about_and_the_others_load(): void
    {
        LegacySecretProvider::$failing = ['broken'];
        $this->register('legacy', LegacySecretProvider::class, ['alpha', 'broken', 'beta']);

        $this->assertSame(
            '**redacted** and **redacted**',
            Scrubber::processMessage('legacy-alpha-value and legacy-beta-value')
        );
        $this->assertSame(
            ["Scrubber: failed to retrieve secret 'broken' from provider legacy: RuntimeException"],
            $this->warnings()
        );
    }

    public function test_a_two_method_provider_key_that_fails_throws_in_strict_mode(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        LegacySecretProvider::$failing = ['broken'];
        $this->register('legacy', LegacySecretProvider::class, ['alpha', 'broken']);

        try {
            Scrubber::processMessage('legacy-alpha-value');
            $this->fail('Expected the strict failure.');
        } catch (SecretProviderException $e) {
            $this->assertSame("Scrubber: failed to retrieve secret 'broken' from provider legacy: RuntimeException", $e->getMessage());
            $this->assertStringNotContainsString('upstream-body-sentinel-5b6a', (string) $e);
        }
    }

    // --- The optional per-key capability -----------------------------------

    /**
     * A getSecretsForKey() that is not public and static is not the optional
     * capability; SecretManager falls back to getSpecificSecret().
     *
     * @return array<string, array{0: class-string}>
     */
    public static function uncallablePerKeyMethods(): array
    {
        return [
            'protected static' => [ProtectedPerKeyProvider::class],
            'private static' => [PrivatePerKeyProvider::class],
            'public, not static' => [InstancePerKeyProvider::class],
            'protected static, with __callStatic' => [MagicPerKeyProvider::class],
        ];
    }

    #[DataProvider('uncallablePerKeyMethods')]
    public function test_a_per_key_method_that_is_not_publicly_callable_is_not_selected(string $class): void
    {
        $this->register('legacy', $class, ['alpha']);

        $this->assertSame(['alpha' => 'legacy-alpha-value'], self::plain(SecretManager::getSecrets($class)));
        $this->assertSame(['alpha'], LegacySecretProvider::$specificCalls);
        $this->assertSame([], $this->warnings());
    }

    public function test_a_public_static_per_key_method_is_selected(): void
    {
        $this->register('legacy', PublicPerKeyProvider::class, ['alpha']);

        $this->assertSame(
            ['alpha.user' => 'legacy-alpha-user', 'alpha.password' => 'legacy-alpha-password'],
            self::plain(SecretManager::getSecrets(PublicPerKeyProvider::class))
        );
        $this->assertSame([], LegacySecretProvider::$specificCalls);
    }

    // --- The addSecretsFromValue() hook ------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function hookedProviders(): array
    {
        return ['aws' => ['aws'], 'azure' => ['azure'], 'google' => ['google']];
    }

    /**
     * @return array{0: class-string, 1: class-string, 2: array<string, string>}
     *                                                                           [client, hooked provider subclass, listing row for "alpha"]
     */
    private static function hookWiring(string $provider): array
    {
        return match ($provider) {
            'aws' => [AwsSecretsManagerClient::class, HookedAwsSecretsManager::class, ['Name' => 'alpha']],
            'azure' => [AzureKeyVaultClient::class, HookedAzureKeyVault::class, ['name' => 'alpha']],
            'google' => [GoogleSecretManagerClient::class, HookedGoogleSecretManager::class, ['name' => 'alpha']],
        };
    }

    private function mockClient(string $provider, mixed $response): string
    {
        [$clientClass, $hooked, $row] = self::hookWiring($provider);
        $client = Mockery::mock($clientClass);
        $client->shouldReceive('listSecrets')->andReturn([$row]);
        $client->shouldReceive('getSecretValue')->with('alpha')->andReturn($response);
        $this->instance($clientClass, $client);

        return $hooked;
    }

    #[DataProvider('hookedProviders')]
    public function test_a_subclass_override_of_add_secrets_from_value_applies_to_wildcard_discovery(string $provider): void
    {
        $hooked = $this->mockClient($provider, ['name' => 'alpha', 'value' => 'value-alpha-1234']);
        $this->register($provider, $hooked, ['*']);

        $this->assertSame(['alpha.hooked' => 'VALUE-ALPHA-1234'], self::plain($hooked::getAllSecrets()));
        $this->assertSame(['alpha' => 'value-alpha-1234'], HookProbe::$values);
    }

    #[DataProvider('hookedProviders')]
    public function test_a_subclass_override_of_add_secrets_from_value_applies_to_configured_keys(string $provider): void
    {
        $hooked = $this->mockClient($provider, ['name' => 'alpha', 'value' => 'value-alpha-1234']);
        $this->register($provider, $hooked, ['alpha']);

        $this->assertSame(['alpha.hooked' => 'VALUE-ALPHA-1234'], self::plain(SecretManager::getSecrets($hooked)));
        $this->assertSame(['alpha.hooked' => 'VALUE-ALPHA-1234'], self::plain($hooked::getAllSecrets()));
    }

    #[DataProvider('hookedProviders')]
    public function test_add_secrets_from_value_only_sees_a_validated_response(string $provider): void
    {
        $hooked = $this->mockClient($provider, ['name' => 'alpha']);
        $this->register($provider, $hooked, ['*']);

        $this->assertSame([], self::plain($hooked::getAllSecrets()));
        $this->assertSame([], HookProbe::$values);
        $this->assertSame(
            ["Scrubber: failed to retrieve secret 'alpha' from provider {$provider}: unexpected response"],
            $this->warnings()
        );
    }
}

/**
 * Records what reached a hooked provider's addSecretsFromValue().
 */
final class HookProbe
{
    /** @var array<string, string> */
    public static array $values = [];

    public static function add(Collection $collection, string $name, string $value): void
    {
        self::$values[$name] = $value;
        $collection->push(new Secret($name.'.hooked', strtoupper($value)));
    }
}

class HookedAwsSecretsManager extends AwsSecretsManager
{
    protected static function addSecretsFromValue(Collection $collection, string $name, string $value): void
    {
        HookProbe::add($collection, $name, $value);
    }
}

class HookedAzureKeyVault extends AzureKeyVault
{
    protected static function addSecretsFromValue(Collection $collection, string $name, string $value): void
    {
        HookProbe::add($collection, $name, $value);
    }
}

class HookedGoogleSecretManager extends GoogleSecretManager
{
    protected static function addSecretsFromValue(Collection $collection, string $name, string $value): void
    {
        HookProbe::add($collection, $name, $value);
    }
}

class ProtectedPerKeyProvider extends LegacySecretProvider
{
    protected static function getSecretsForKey(string $key): Collection
    {
        throw new LogicException('a protected per-key method was selected');
    }
}

class PrivatePerKeyProvider extends LegacySecretProvider
{
    private static function getSecretsForKey(string $key): Collection
    {
        throw new LogicException('a private per-key method was selected');
    }
}

class InstancePerKeyProvider extends LegacySecretProvider
{
    public function getSecretsForKey(string $key): Collection
    {
        throw new LogicException('an instance per-key method was selected');
    }
}

class MagicPerKeyProvider extends LegacySecretProvider
{
    protected static function getSecretsForKey(string $key): Collection
    {
        throw new LogicException('a protected per-key method was selected');
    }

    public static function __callStatic(string $method, array $arguments): mixed
    {
        throw new LogicException("{$method} was called through __callStatic");
    }
}

class PublicPerKeyProvider extends LegacySecretProvider
{
    public static function getSecretsForKey(string $key): Collection
    {
        return new Collection([
            new Secret("{$key}.user", "legacy-{$key}-user"),
            new Secret("{$key}.password", "legacy-{$key}-password"),
        ]);
    }
}
