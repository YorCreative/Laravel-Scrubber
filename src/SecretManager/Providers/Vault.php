<?php

namespace YorCreative\Scrubber\SecretManager\Providers;

use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretDepthLimitException;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretValueExtractor;
use YorCreative\Scrubber\Services\SecretService;

class Vault implements SecretProviderInterface
{
    protected const MAX_RECURSION_DEPTH = 10;

    /**
     * @deprecated Returns only the first string field of the secret; use
     *             getSecretsForKey() to get every field.
     *
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function getSpecificSecret(string $key): Secret
    {
        $secretData = self::getClient()->getSecret($key);

        // Find the first string value in the secret data
        foreach ($secretData as $dataKey => $value) {
            if (is_string($value) && ! empty($value)) {
                return new Secret($key.'.'.$dataKey, $value);
            }
        }

        // Fallback: JSON encode the entire data if no simple string found
        $value = json_encode($secretData);
        if ($value === false) {
            throw SecretProviderException::failure('vault', 'value could not be encoded', SecretProviderException::secret($key), 'read');
        }

        return new Secret($key, $value);
    }

    /**
     * Every scrubbable field of one configured secret, flattened the same way
     * as wildcard discovery.
     *
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function getSecretsForKey(string $key): Collection
    {
        return SecretValueExtractor::fromData($key, self::getClient()->getSecret($key));
    }

    /**
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function getAllSecrets(): Collection
    {
        $client = self::getClient();
        $keys = Config::get('scrubber.secret_manager.providers.vault.keys', ['*']);
        $secretCollection = new Collection;

        if (in_array('*', $keys)) {
            self::fetchSecretsRecursively($client, '', $secretCollection, 0, SecretService::continueOnFailure());
        } else {
            foreach ($keys as $key) {
                try {
                    $secretCollection->push(...self::getSecretsForKey($key)->all());
                } catch (\Throwable $e) {
                    SecretService::failOrWarn(SecretProviderException::fromThrowable('vault', $e, SecretProviderException::secret((string) $key), 'retrieve'));
                }
            }
        }

        return $secretCollection;
    }

    /**
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected static function getClient(): VaultClient
    {
        try {
            return app(VaultClient::class);
        } catch (Exception $e) {
            throw SecretProviderException::fromThrowable('vault', $e);
        }
    }

    /**
     * Load every secret below $path, one directory listing at a time.
     *
     * A directory that cannot be listed is incomplete discovery: what is
     * below it is unknown, so in strict mode it fails loading, and otherwise
     * it is warned about by name while its siblings still load. Vault lists a
     * secret "app" and a directory "app/" as separate entries; reading the
     * one says nothing about the other, so a directory is never read back as
     * a secret.
     *
     * @param  string  $path  the directory, without a trailing slash; '' for the root
     *
     * @throws SecretProviderException in strict mode
     */
    protected static function fetchSecretsRecursively(VaultClient $client, string $path, Collection $collection, int $depth, bool $continueOnFailure = true): void
    {
        if ($depth >= self::MAX_RECURSION_DEPTH) {
            // Secrets below here are not loaded, so say so, as for values
            // nested too deeply (see SecretValueExtractor::fromData()).
            SecretService::failOrWarn(new SecretDepthLimitException($path, self::MAX_RECURSION_DEPTH, directory: true), $continueOnFailure);

            return;
        }

        $directory = $path === '' ? null : SecretProviderException::directory($path.'/');

        // Only the listing is guarded here: a strict-mode failure further
        // down must reach the caller, not be taken for this directory's.
        try {
            $keys = $client->listSecrets($path);
        } catch (\Throwable $e) {
            SecretService::failOrWarn(SecretProviderException::fromThrowable('vault', $e, $directory, 'list'), $continueOnFailure);

            return;
        }

        $position = 0;

        foreach ($keys as $key) {
            $position++;

            // An entry is a non-empty name, a directory's ending in "/".
            if (! is_string($key) || rtrim($key, '/') === '') {
                $entry = SecretProviderException::entry($position).($directory === null ? '' : ' of '.$directory);
                SecretService::failOrWarn(SecretProviderException::failure('vault', 'invalid secret metadata', $entry, 'list'), $continueOnFailure);

                continue;
            }

            $cleanKey = rtrim($key, '/');
            $fullPath = $path === '' ? $cleanKey : $path.'/'.$cleanKey;

            if (str_ends_with($key, '/')) {
                self::fetchSecretsRecursively($client, $fullPath, $collection, $depth + 1, $continueOnFailure);

                continue;
            }

            try {
                self::addSecretsFromData($collection, $fullPath, $client->getSecret($fullPath));
            } catch (\Throwable $e) {
                if (SecretProviderException::isWithoutValue($e)) {
                    continue;
                }

                SecretService::failOrWarn(SecretProviderException::fromThrowable('vault', $e, SecretProviderException::secret($fullPath), 'retrieve'), $continueOnFailure);
            }
        }
    }

    protected static function addSecretsFromData(Collection $collection, string $path, array $data, int $depth = 0): void
    {
        $collection->push(...SecretValueExtractor::fromData($path, $data, $depth)->all());
    }
}
