<?php

namespace YorCreative\Scrubber\SecretManager\Providers\Concerns;

use Illuminate\Support\Collection;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Services\SecretService;

/**
 * Wildcard discovery for a provider whose client lists every secret's
 * metadata and reads one secret's value by name: AWS, Azure and Google.
 *
 * Each listed secret is its own failure boundary, its metadata included. A
 * row with no usable name and a failed or unusable read follow the same
 * policy: in strict mode the first one throws; otherwise it is warned about
 * and the secrets on both sides of it still load. A row is identified by its
 * position, never by what it held.
 */
trait ReadsListedSecrets
{
    /**
     * The name a listing row reads its secret by, or null when it has no
     * usable one. Must accept any value, the row being upstream data.
     */
    abstract protected static function listedName(mixed $row): ?string;

    /**
     * Add the secrets one validated read yields. Shipped in v3.10.0 as an
     * extension point; a subclass may override it, and it applies to both
     * wildcard discovery and configured keys.
     */
    abstract protected static function addSecretsFromValue(Collection $collection, string $name, string $value): void;

    /**
     * @param  string  $provider  the provider's registry key, for diagnostics
     * @param  object  $client  with listSecrets(): array and getSecretValue(string): array
     *
     * @throws SecretProviderException when the listing fails, or in strict
     *                                 mode when a listed secret does
     */
    protected static function readListedSecrets(string $provider, object $client, Collection $collection): void
    {
        try {
            $rows = $client->listSecrets();
        } catch (\Throwable $e) {
            // Nothing was discovered, so this is the provider's failure as a
            // whole; SecretService applies the policy to it.
            throw SecretProviderException::fromThrowable($provider, $e, action: 'list');
        }

        $position = 0;

        foreach ($rows as $row) {
            $position++;
            $name = null;

            try {
                $name = static::listedName($row);

                if ($name === null) {
                    throw SecretProviderException::failure($provider, 'invalid secret metadata', SecretProviderException::entry($position), 'list');
                }

                $collection->push(...self::secretsFromResponse($provider, $name, $client->getSecretValue($name))->all());
            } catch (\Throwable $e) {
                if (SecretProviderException::isWithoutValue($e)) {
                    continue;
                }

                SecretService::failOrWarn(SecretProviderException::fromThrowable(
                    $provider,
                    $e,
                    $name === null ? SecretProviderException::entry($position) : SecretProviderException::secret($name),
                    'retrieve'
                ));
            }
        }
    }

    /**
     * Every scrubbable leaf of one read, once the client's answer is known
     * to hold a name and a value. Only then is it handed to
     * addSecretsFromValue(), late-bound so a subclass override applies.
     *
     * @throws SecretProviderException for an answer without them
     */
    protected static function secretsFromResponse(string $provider, string $requested, mixed $response): Collection
    {
        if (! is_array($response)
            || ! is_string($response['name'] ?? null) || $response['name'] === ''
            || ! is_string($response['value'] ?? null)) {
            throw SecretProviderException::failure($provider, 'unexpected response', SecretProviderException::secret($requested), 'retrieve');
        }

        $secrets = new Collection;
        static::addSecretsFromValue($secrets, $response['name'], $response['value']);

        return $secrets;
    }

    /**
     * The first of $fields that $row holds as a non-empty string.
     */
    protected static function firstName(mixed $row, string ...$fields): ?string
    {
        if (! is_array($row)) {
            return null;
        }

        foreach ($fields as $field) {
            if (is_string($row[$field] ?? null) && $row[$field] !== '') {
                return $row[$field];
            }
        }

        return null;
    }
}
