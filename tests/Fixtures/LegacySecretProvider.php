<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Illuminate\Support\Collection;
use RuntimeException;
use YorCreative\Scrubber\SecretManager\Providers\SecretProviderInterface;
use YorCreative\Scrubber\SecretManager\Secret;

/**
 * A third-party provider written against v3.10.0: it implements only the
 * interface's original two methods. Each key $key holds "legacy-{$key}-value",
 * except a key listed in $failing, whose read throws.
 */
class LegacySecretProvider implements SecretProviderInterface
{
    /** @var string[] */
    public static array $keys = [];

    /** @var string[] */
    public static array $failing = [];

    /** @var string[] keys read through getSpecificSecret(), in order */
    public static array $specificCalls = [];

    public static int $allCalls = 0;

    public static function reset(): void
    {
        self::$keys = [];
        self::$failing = [];
        self::$specificCalls = [];
        self::$allCalls = 0;
    }

    public static function getAllSecrets(): Collection
    {
        self::$allCalls++;

        return new Collection(array_map(fn (string $key) => new Secret($key, self::valueOf($key)), self::$keys));
    }

    public static function getSpecificSecret(string $key): Secret
    {
        self::$specificCalls[] = $key;

        if (in_array($key, self::$failing, true)) {
            throw new RuntimeException('upstream-body-sentinel-5b6a');
        }

        return new Secret($key, self::valueOf($key));
    }

    public static function valueOf(string $key): string
    {
        return "legacy-{$key}-value";
    }
}
