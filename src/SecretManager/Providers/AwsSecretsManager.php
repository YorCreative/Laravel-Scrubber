<?php

namespace YorCreative\Scrubber\SecretManager\Providers;

use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\SecretManager\Providers\Concerns\ReadsListedSecrets;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretValueExtractor;
use YorCreative\Scrubber\Services\SecretService;

class AwsSecretsManager implements SecretProviderInterface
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
        return self::secretsFromResponse('aws', $key, self::getClient()->getSecretValue($key));
    }

    /**
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function getAllSecrets(): Collection
    {
        $client = self::getClient();
        $keys = Config::get('scrubber.secret_manager.providers.aws.keys', ['*']);
        $secretCollection = new Collection;

        if (in_array('*', $keys)) {
            self::readListedSecrets('aws', $client, $secretCollection);
        } else {
            foreach ($keys as $key) {
                try {
                    $secretCollection->push(...self::getSecretsForKey($key)->all());
                } catch (\Throwable $e) {
                    SecretService::failOrWarn(SecretProviderException::fromThrowable('aws', $e, SecretProviderException::secret((string) $key), 'retrieve'));
                }
            }
        }

        return $secretCollection;
    }

    protected static function listedName(mixed $row): ?string
    {
        return self::firstName($row, 'Name', 'ARN');
    }

    /**
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected static function getClient(): AwsSecretsManagerClient
    {
        try {
            return app(AwsSecretsManagerClient::class);
        } catch (Exception $e) {
            // The class only: it tells a missing SDK from a bad credential
            // without carrying the message.
            throw SecretProviderException::fromThrowable('aws', $e);
        }
    }

    protected static function addSecretsFromValue(Collection $collection, string $name, string $value): void
    {
        $collection->push(...SecretValueExtractor::fromValue($name, $value)->all());
    }
}
