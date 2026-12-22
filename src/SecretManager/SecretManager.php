<?php

namespace YorCreative\Scrubber\SecretManager;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Services\SecretService;

class SecretManager
{
    /**
     * @throws SecretProviderException when a configured key fails and
     *                                 continue_on_failure is false
     */
    public static function getSecrets(string $provider): Collection
    {
        $providerKey = self::getProviderKey($provider);

        if ($providerKey === null) {
            // Unknown provider - just call getAllSecrets
            return $provider::getAllSecrets();
        }

        $keys = Config::get("scrubber.secret_manager.providers.{$providerKey}.keys", ['*']);

        if (in_array('*', $keys)) {
            return $provider::getAllSecrets();
        }

        $secretCollection = new Collection;

        foreach ($keys as $key) {
            try {
                $secretCollection->push(...self::getSecretsForKey($provider, $key)->all());
            } catch (\Throwable $e) {
                SecretService::failOrWarn(SecretProviderException::fromThrowable($providerKey, $e, SecretProviderException::secret((string) $key), 'retrieve'));
            }
        }

        return $secretCollection;
    }

    /**
     * Built-in providers flatten every field of a configured secret through
     * getSecretsForKey(); a provider without it still gets its single
     * getSpecificSecret() value.
     */
    protected static function getSecretsForKey(string $provider, string $key): Collection
    {
        if (self::hasSecretsForKey($provider)) {
            return $provider::getSecretsForKey($key);
        }

        return new Collection([$provider::getSpecificSecret($key)]);
    }

    /**
     * Whether $provider implements the optional capability: a public static
     * getSecretsForKey(). method_exists() alone is not enough: it is also
     * true for a protected, private or instance method of that name, which
     * this class cannot call (and a __callStatic() would intercept).
     */
    private static function hasSecretsForKey(string $provider): bool
    {
        if (! method_exists($provider, 'getSecretsForKey')) {
            return false;
        }

        $method = new \ReflectionMethod($provider, 'getSecretsForKey');

        return $method->isPublic() && $method->isStatic();
    }

    /**
     * Get the config key for a provider class.
     */
    protected static function getProviderKey(string $providerClass): ?string
    {
        $providers = SecretService::$providers;

        foreach ($providers as $key => $class) {
            if ($class === $providerClass) {
                return $key;
            }
        }

        return null;
    }
}
