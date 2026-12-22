<?php

namespace YorCreative\Scrubber\Clients;

use Aws\Exception\AwsException;
use Aws\SecretsManager\SecretsManagerClient;
use Illuminate\Support\Facades\Config;
use YorCreative\Scrubber\Exceptions\MissingDependencyException;
use YorCreative\Scrubber\Exceptions\SecretProviderException;

class AwsSecretsManagerClient
{
    protected object $client;

    /**
     * @param  object|null  $client  a stand-in for the SDK client, for tests
     *                               that cannot install the SDK; omitted, the
     *                               SDK's own client is built from config
     */
    public function __construct(?object $client = null)
    {
        if ($client !== null) {
            $this->client = $client;

            return;
        }

        if (! class_exists(SecretsManagerClient::class)) {
            throw MissingDependencyException::forPackage('aws/aws-sdk-php', 'AWS Secrets Manager');
        }

        $config = [
            'version' => Config::get('scrubber.secret_manager.providers.aws.version', 'latest'),
            'region' => Config::get('scrubber.secret_manager.providers.aws.region', 'us-east-1'),
        ];

        $credentials = Config::get('scrubber.secret_manager.providers.aws.credentials');
        if (! empty($credentials['key']) && ! empty($credentials['secret'])) {
            $config['credentials'] = [
                'key' => $credentials['key'],
                'secret' => $credentials['secret'],
            ];
        }

        $this->client = new SecretsManagerClient($config);
    }

    /**
     * @throws SecretProviderException
     */
    public function listSecrets(): array
    {
        try {
            $secrets = [];
            $nextToken = null;

            do {
                $params = [];
                if ($nextToken) {
                    $params['NextToken'] = $nextToken;
                }

                $result = $this->client->listSecrets($params);
                $secrets = array_merge($secrets, $result->get('SecretList') ?? []);
                $nextToken = $result->get('NextToken');
            } while ($nextToken);

            return $secrets;
        } catch (AwsException $e) {
            throw new SecretProviderException('Failed to list AWS secrets: '.$e->getMessage(), 0, $e);
        } catch (\Exception $e) {
            throw new SecretProviderException('Failed to list AWS secrets: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * @throws SecretProviderException
     */
    public function getSecretValue(string $secretId): array
    {
        try {
            $result = $this->client->getSecretValue([
                'SecretId' => $secretId,
            ]);

            $secretValue = $result->get('SecretString');
            if ($secretValue === null) {
                $binaryData = $result->get('SecretBinary');
                // The SDK's response parser has already base64-decoded this
                // blob; decoding again corrupts the bytes. Null when the answer
                // held neither, which the provider reports.
                $secretValue = $binaryData === null ? null : (string) $binaryData;
            }

            return [
                'name' => $result->get('Name'),
                'value' => $secretValue,
            ];
        } catch (AwsException $e) {
            throw new SecretProviderException('Failed to get AWS secret: '.$e->getMessage(), 0, $e);
        } catch (\Exception $e) {
            throw new SecretProviderException('Failed to get AWS secret: '.$e->getMessage(), 0, $e);
        }
    }
}
