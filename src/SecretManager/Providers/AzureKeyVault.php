<?php

namespace YorCreative\Scrubber\SecretManager\Providers;

use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\SecretManager\Providers\Concerns\ReadsListedSecrets;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretValueExtractor;
use YorCreative\Scrubber\Services\SecretService;

class AzureKeyVault implements SecretProviderInterface
{
    use ReadsListedSecrets;

    /**
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function getSpecificSecret(string $key): Secret
    {
        $secretData = self::getClient()->getSecretValue($key);

        return new Secret($secretData['name'], $secretData['value']);
    }

    /**
     * Every scrubbable leaf of one configured secret, flattened the same way as
     * wildcard discovery.
     *
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function getSecretsForKey(string $key): Collection
    {
        return self::secretsFromResponse('azure', $key, self::getClient()->getSecretValue($key));
    }

    /**
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function getAllSecrets(): Collection
    {
        $client = self::getClient();
        $keys = Config::get('scrubber.secret_manager.providers.azure.keys', ['*']);
        $secretCollection = new Collection;

        if (in_array('*', $keys)) {
            self::readListedSecrets('azure', $client, $secretCollection);
        } else {
            foreach ($keys as $key) {
                try {
                    $secretCollection->push(...self::getSecretsForKey($key)->all());
                } catch (\Throwable $e) {
                    SecretService::failOrWarn(SecretProviderException::fromThrowable('azure', $e, SecretProviderException::secret((string) $key), 'retrieve'));
                }
            }
        }

        return $secretCollection;
    }

    protected static function listedName(mixed $row): ?string
    {
        return self::firstName($row, 'name');
    }

    /**
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected static function getClient(): AzureKeyVaultClient
    {
        try {
            return app(AzureKeyVaultClient::class);
        } catch (Exception $e) {
            throw SecretProviderException::fromThrowable('azure', $e);
        }
    }

    protected static function addSecretsFromValue(Collection $collection, string $name, string $value): void
    {
        $collection->push(...SecretValueExtractor::fromValue($name, $value)->all());
    }

    protected static function addSecretsFromData(Collection $collection, string $path, array $data, int $depth): void
    {
        $collection->push(...SecretValueExtractor::fromData($path, $data, $depth)->all());
    }
}
