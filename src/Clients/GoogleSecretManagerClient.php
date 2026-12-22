<?php

namespace YorCreative\Scrubber\Clients;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Config;
use YorCreative\Scrubber\Exceptions\SecretProviderException;

/**
 * Google Cloud Secret Manager client using REST API.
 *
 * Supports two authentication methods:
 * - Application Default Credentials (auto-detected in GCP environments)
 * - Direct access token
 */
class GoogleSecretManagerClient
{
    protected Client $httpClient;

    protected string $projectId;

    protected string $accessToken;

    protected const API_BASE = 'https://secretmanager.googleapis.com';

    /**
     * Part of every request path: a path starting with "/" replaces the
     * base URI's own.
     */
    protected const API_VERSION = '/v1';

    public function __construct(?Client $httpClient = null)
    {
        $this->projectId = (string) Config::get('scrubber.secret_manager.providers.google.project_id');

        if ($this->projectId === '') {
            throw (new SecretProviderException('Google Cloud project not configured. Provide a project_id.'))->because('project not configured');
        }

        $this->accessToken = $this->resolveAccessToken();

        $this->httpClient = $httpClient ?? new Client([
            'base_uri' => self::API_BASE,
            'timeout' => 30,
            'connect_timeout' => 10,
            'headers' => [
                'Authorization' => 'Bearer '.$this->accessToken,
                'Content-Type' => 'application/json',
            ],
        ]);
    }

    /**
     * List all secrets in the project.
     *
     * @throws SecretProviderException
     */
    public function listSecrets(): array
    {
        try {
            $secrets = [];
            $pageToken = null;
            $seen = [];

            do {
                if ($pageToken !== null && isset($seen[$pageToken])) {
                    throw (new SecretProviderException('Google Cloud listed the same page of secrets twice'))->because('repeated page');
                }

                $seen[(string) $pageToken] = true;
                $query = ['pageSize' => 100];
                if ($pageToken) {
                    $query['pageToken'] = $pageToken;
                }

                $response = $this->httpClient->get(self::API_VERSION."/projects/{$this->projectId}/secrets", [
                    'query' => $query,
                ]);
                $data = json_decode($response->getBody()->getContents(), true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw (new SecretProviderException('Invalid JSON response from Google Cloud: '.json_last_error_msg()))->because('invalid JSON response');
                }

                // A project without secrets is answered with {}.
                if (! is_array($data) || isset($data['error']) || ! is_array($data['secrets'] ?? [])) {
                    throw (new SecretProviderException('Unexpected response from Google Cloud: no list of secrets'))->because('unexpected response');
                }

                foreach ($data['secrets'] ?? [] as $secret) {
                    // A row without a usable name keeps its place, unnamed:
                    // the provider reports it and still loads the rows around it.
                    $fullName = is_array($secret) && is_string($secret['name'] ?? null) ? $secret['name'] : null;

                    $secrets[] = [
                        'name' => $fullName === null ? null : basename($fullName),
                        'fullName' => $fullName,
                    ];
                }

                $pageToken = $data['nextPageToken'] ?? null;
            } while ($pageToken);

            return $secrets;
        } catch (GuzzleException $e) {
            throw new SecretProviderException('Failed to list Google Cloud secrets: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * Get the latest version of a secret.
     *
     * @throws SecretProviderException
     */
    public function getSecretValue(string $name, string $version = 'latest'): array
    {
        try {
            $response = $this->httpClient->get(
                self::API_VERSION."/projects/{$this->projectId}/secrets/{$name}/versions/{$version}:access"
            );
            $data = json_decode($response->getBody()->getContents(), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw (new SecretProviderException('Invalid JSON response from Google Cloud: '.json_last_error_msg()))->because('invalid JSON response');
            }

            // GCP returns base64-encoded payload
            // GCP leaves the data of an empty secret out of its payload. Null
            // when there is no usable payload, which the provider reports.
            $value = null;
            $payload = is_array($data) ? ($data['payload'] ?? null) : null;
            if (is_array($payload) && is_string($payload['data'] ?? '')) {
                $decoded = base64_decode($payload['data'] ?? '', true);
                $value = $decoded !== false ? $decoded : null;
            }

            return [
                'name' => $name,
                'value' => $value,
            ];
        } catch (GuzzleException $e) {
            $failure = new SecretProviderException('Failed to get Google Cloud secret: '.$e->getMessage(), 0, $e);

            throw self::saysNoVersion($e) ? $failure->because(SecretProviderException::NO_CURRENT_VERSION) : $failure;
        }
    }

    /**
     * 404 for a secret without versions, and FAILED_PRECONDITION for one whose
     * latest version is disabled or destroyed.
     */
    private static function saysNoVersion(GuzzleException $failure): bool
    {
        $response = $failure instanceof RequestException ? $failure->getResponse() : null;

        if ($response?->getStatusCode() === 404) {
            return true;
        }

        $body = $response === null ? null : json_decode((string) $response->getBody(), true);

        return is_array($body) && is_array($body['error'] ?? null) && ($body['error']['status'] ?? null) === 'FAILED_PRECONDITION';
    }

    /**
     * Resolve the access token using configured authentication method.
     *
     * @throws SecretProviderException
     */
    protected function resolveAccessToken(): string
    {
        // Option 1: Direct access token
        $token = Config::get('scrubber.secret_manager.providers.google.access_token');
        if (! empty($token)) {
            return $token;
        }

        // Option 2: Application Default Credentials (GCE, Cloud Run, GKE, Cloud Functions)
        if ($this->isRunningOnGcp()) {
            return $this->getMetadataToken();
        }

        throw (new SecretProviderException(
            'Google Cloud Secret Manager authentication not configured. '.
            'Provide access_token or run in a GCP environment with Application Default Credentials.'
        ))->because('authentication not configured');
    }

    /**
     * Check if running in a GCP environment by attempting to reach the metadata server.
     */
    protected function isRunningOnGcp(): bool
    {
        // Skip metadata check in testing environments
        if (app()->runningUnitTests()) {
            return false;
        }

        try {
            $client = new Client(['timeout' => 1]);
            $response = $client->get('http://metadata.google.internal/computeMetadata/v1/', [
                'headers' => ['Metadata-Flavor' => 'Google'],
            ]);

            return $response->getStatusCode() === 200;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Get access token from GCP metadata server.
     *
     * @throws SecretProviderException
     */
    protected function getMetadataToken(): string
    {
        try {
            $client = new Client(['timeout' => 5]);
            $response = $client->get(
                'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token',
                [
                    'headers' => ['Metadata-Flavor' => 'Google'],
                ]
            );

            $data = json_decode($response->getBody()->getContents(), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw (new SecretProviderException('Invalid JSON response from GCP metadata server: '.json_last_error_msg()))->because('invalid JSON response');
            }
            if (! isset($data['access_token'])) {
                throw (new SecretProviderException('Invalid response from GCP metadata server: missing access_token'))->because('unexpected response');
            }

            return $data['access_token'];
        } catch (GuzzleException $e) {
            throw new SecretProviderException(
                'Failed to get access token from GCP metadata server: '.$e->getMessage(),
                0,
                $e
            );
        }
    }
}
