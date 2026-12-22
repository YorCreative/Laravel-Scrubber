<?php

namespace YorCreative\Scrubber\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\SecretManager\Providers\AwsSecretsManager;
use YorCreative\Scrubber\SecretManager\Providers\AzureKeyVault;
use YorCreative\Scrubber\SecretManager\Providers\Gitlab;
use YorCreative\Scrubber\SecretManager\Providers\GoogleSecretManager;
use YorCreative\Scrubber\SecretManager\Providers\Vault;
use YorCreative\Scrubber\SecretManager\SecretManager;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\SecretLoader;

class SecretService
{
    public static array $providers = [
        'gitlab' => Gitlab::class,
        'aws' => AwsSecretsManager::class,
        'vault' => Vault::class,
        'azure' => AzureKeyVault::class,
        'google' => GoogleSecretManager::class,
    ];

    /**
     * Warnings held back while secrets load; see warn().
     *
     * @var string[]
     */
    protected static array $heldWarnings = [];

    /**
     * How often one warning is logged again, in seconds.
     */
    protected const WARNING_INTERVAL = 3600;

    /**
     * When each warning was last logged in this process. Secrets are loaded
     * again for every request and job, so one secret that cannot be read
     * would otherwise be warned about by every job of a worker.
     *
     * @var array<string, int>
     */
    protected static array $loggedWarnings = [];

    /**
     * Log a secret-loading warning once it can be scrubbed.
     *
     * Secrets usually load inside a log processor, so a warning logged then
     * is scrubbed before the secrets it might carry -- in its message or in
     * data a processor adds, such as Laravel Context -- are known. While
     * secrets load, the warning is held instead and logged by flushWarnings()
     * once the regex repository is complete.
     */
    public static function warn(string $message): void
    {
        if (SecretLoader::isLoading()) {
            self::$heldWarnings[] = $message;

            return;
        }

        self::logWarning($message);
    }

    private static function logWarning(string $message): void
    {
        $now = now()->getTimestamp();

        if ($now - (self::$loggedWarnings[$message] ?? 0) < self::WARNING_INTERVAL) {
            return;
        }

        self::$loggedWarnings[$message] = $now;

        try {
            Log::warning($message);
        } catch (\Throwable $e) {
            // It was not written, so it still has to be said.
            unset(self::$loggedWarnings[$message]);

            throw $e;
        }
    }

    /**
     * Forget which warnings were logged, so they are logged again.
     */
    public static function resetWarnings(): void
    {
        self::$loggedWarnings = [];
    }

    /**
     * Log the warnings held while secrets loaded.
     */
    public static function flushWarnings(): void
    {
        if (SecretLoader::isLoading()) {
            return;
        }

        $held = self::$heldWarnings;
        self::$heldWarnings = [];

        foreach ($held as $message) {
            self::logWarning($message);
        }
    }

    /**
     * Drop the warnings held while secrets loaded, when the build failed and
     * no complete repository will exist to scrub them with.
     */
    public static function discardWarnings(): void
    {
        self::$heldWarnings = [];
    }

    public static function isEnabled(): bool
    {
        return Config::get('scrubber.secret_manager.enabled') ?? false;
    }

    /**
     * Whether a failing provider or key is skipped (true) or aborts loading (false).
     */
    public static function continueOnFailure(): bool
    {
        return (bool) Config::get('scrubber.secret_manager.continue_on_failure', true);
    }

    /**
     * Apply the failure policy to one failed item: throw it in strict mode,
     * otherwise warn with its message and let the caller move on.
     *
     * @param  bool|null  $continueOnFailure  the policy to apply; null reads
     *                                        continueOnFailure()
     *
     * @throws SecretProviderException in strict mode
     */
    public static function failOrWarn(SecretProviderException $failure, ?bool $continueOnFailure = null): void
    {
        if (! ($continueOnFailure ?? self::continueOnFailure())) {
            throw $failure;
        }

        self::warn($failure->getMessage());
    }

    /**
     * The provider classes of every enabled entry in
     * secret_manager.providers. A disabled entry is ignored, registered or
     * not. An enabled entry with no provider registered under its name fails
     * loading in strict mode; otherwise it is warned about and skipped.
     *
     * @throws SecretProviderException in strict mode, for an enabled provider
     *                                 that is not registered
     */
    public static function getEnabledProviders(): Collection
    {
        $enabledProviders = new Collection;
        $configuredProviders = Config::get('scrubber.secret_manager.providers', []);

        foreach ($configuredProviders as $key => $configuration) {
            if (! isset($configuration['enabled']) || ! $configuration['enabled']) {
                continue;
            }

            if (! isset(self::$providers[$key])) {
                self::failOrWarn(SecretProviderException::failure((string) $key, 'provider is not registered'));

                continue;
            }

            $enabledProviders->push(self::$providers[$key]);
        }

        return $enabledProviders;
    }

    /**
     * The name a provider class is reported under: its key in $providers, or
     * the class itself for one that is not registered.
     */
    public static function providerName(string $provider): string
    {
        $key = array_search($provider, self::$providers, true);

        return $key === false ? $provider : (string) $key;
    }

    public static function loadSecrets(Collection $providers): Collection
    {
        $secrets = new Collection;

        $providers->each(function ($provider) use (&$secrets) {
            $secrets = $secrets->merge(self::loadProviderSecrets($provider));
        });

        return $secrets;
    }

    /**
     * Everything one provider returns -- unchecked: entries are validated one
     * by one as they are registered (see SecretLoader). A provider that fails
     * as a whole throws a safe diagnostic in strict mode; otherwise it is
     * warned about and yields nothing.
     *
     * @throws SecretProviderException
     */
    public static function loadProviderSecrets(string $provider): Collection
    {
        try {
            return SecretManager::getSecrets($provider);
        } catch (\Throwable $e) {
            self::failOrWarn(SecretProviderException::fromThrowable(self::providerName($provider), $e));

            return new Collection;
        }
    }
}
