<?php

namespace YorCreative\Scrubber\Clients;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Config;
use YorCreative\Scrubber\Exceptions\SecretProviderException;

/**
 * HashiCorp Vault client using REST API.
 *
 * Supports KV v1 and v2 secret engines via direct HTTP calls.
 */
class VaultClient
{
    protected Client $httpClient;

    protected string $host;

    protected string $token;

    protected string $engine;

    protected ?string $namespace;

    protected int $kvVersion;

    public function __construct(?Client $httpClient = null)
    {
        $this->host = Config::get('scrubber.secret_manager.providers.vault.host', 'http://127.0.0.1:8200');
        $this->token = Config::get('scrubber.secret_manager.providers.vault.token')
            ?? throw (new SecretProviderException('Vault authentication not configured. Provide a token.'))->because('authentication not configured');
        $this->engine = Config::get('scrubber.secret_manager.providers.vault.engine', 'secret');
        $this->namespace = Config::get('scrubber.secret_manager.providers.vault.namespace');
        $this->kvVersion = (int) Config::get('scrubber.secret_manager.providers.vault.version', 2);

        $headers = [
            'X-Vault-Token' => $this->token,
            'Content-Type' => 'application/json',
        ];

        if ($this->namespace) {
            $headers['X-Vault-Namespace'] = $this->namespace;
        }

        $this->httpClient = $httpClient ?? new Client([
            'base_uri' => rtrim($this->host, '/'),
            'timeout' => 30,
            'connect_timeout' => 10,
            'headers' => $headers,
        ]);
    }

    /**
     * List secrets at a given path.
     *
     * @throws SecretProviderException
     */
    public function listSecrets(string $path = ''): array
    {
        try {
            $apiPath = $this->buildApiPath($path, true);

            $response = $this->httpClient->request('LIST', $apiPath);
            $data = json_decode($response->getBody()->getContents(), true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw (new SecretProviderException('Invalid JSON response from Vault: '.json_last_error_msg()))->because('invalid JSON response');
            }

            $keys = is_array($data) && is_array($data['data'] ?? null) ? ($data['data']['keys'] ?? null) : null;

            // Vault answers 404 for an empty directory, so a listing without
            // keys is not an empty one.
            return is_array($keys) ? $keys : throw self::unexpected('list secrets');
        } catch (GuzzleException $e) {
            throw new SecretProviderException('Failed to list Vault secrets: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * Get a secret at a given path.
     *
     * @throws SecretProviderException
     */
    public function getSecret(string $path): array
    {
        try {
            $apiPath = $this->buildApiPath($path, false);

            $response = $this->httpClient->get($apiPath);
            // Integers beyond PHP_INT_MAX would otherwise become lossy floats.
            $data = json_decode($response->getBody()->getContents(), true, 512, JSON_BIGINT_AS_STRING);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw (new SecretProviderException('Invalid JSON response from Vault: '.json_last_error_msg()))->because('invalid JSON response');
            }

            $fields = is_array($data) ? ($data['data'] ?? null) : null;

            if ($this->kvVersion === 2) {
                $fields = is_array($fields) ? ($fields['data'] ?? null) : null;
            }

            return is_array($fields) ? $fields : throw self::unexpected('get secret');
        } catch (GuzzleException $e) {
            $failure = new SecretProviderException('Failed to get Vault secret: '.$e->getMessage(), 0, $e);

            throw $this->saysDeleted($e) ? $failure->because(SecretProviderException::NO_CURRENT_VERSION) : $failure;
        }
    }

    /**
     * KV v2 answers 404 for a deleted or destroyed version, but still with
     * its metadata; a path that was never written has none.
     */
    private function saysDeleted(GuzzleException $failure): bool
    {
        if (! $failure instanceof RequestException || $failure->getResponse()?->getStatusCode() !== 404) {
            return false;
        }

        $body = json_decode((string) $failure->getResponse()->getBody(), true);
        $data = is_array($body) ? ($body['data'] ?? null) : null;

        return $this->kvVersion === 2 && is_array($data) && is_array($data['metadata'] ?? null) && ! isset($data['data']);
    }

    private static function unexpected(string $operation): SecretProviderException
    {
        return (new SecretProviderException("Unexpected response from Vault: could not {$operation}"))->because('unexpected response');
    }

    /**
     * Encode what would end the path ("#", "?") or start an escape ("%")
     * where a name holds it. Guzzle encodes the rest, and an escape already in
     * a configured path is kept. So is a KV v2 version at the end of one:
     * "app/db?version=2".
     */
    private static function escape(string $path): string
    {
        return preg_replace_callback('/#|\?(?!version=\d+$)|%(?![0-9A-Fa-f]{2})/', fn (array $match) => rawurlencode($match[0]), $path);
    }

    /**
     * Build the API path for Vault requests.
     */
    protected function buildApiPath(string $path, bool $forList = false): string
    {
        $basePath = Config::get('scrubber.secret_manager.providers.vault.path', '');
        $fullPath = self::escape(trim($basePath.'/'.$path, '/'));

        if ($this->kvVersion === 2) {
            $segment = $forList ? 'metadata' : 'data';

            return "/v1/{$this->engine}/{$segment}/{$fullPath}";
        }

        return "/v1/{$this->engine}/{$fullPath}";
    }
}
