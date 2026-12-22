<?php

namespace YorCreative\Scrubber\SecretManager\Providers;

use Illuminate\Support\Collection;
use YorCreative\Scrubber\SecretManager\Secret;

/**
 * A provider may also implement the optional
 * `public static function getSecretsForKey(string $key): Collection`, returning
 * every scrubbable leaf of one configured secret. SecretManager prefers it to
 * getSpecificSecret() for explicitly configured keys, so structured secrets are
 * flattened the same way as during wildcard discovery.
 */
interface SecretProviderInterface
{
    public static function getAllSecrets(): Collection;

    public static function getSpecificSecret(string $key): Secret;
}
