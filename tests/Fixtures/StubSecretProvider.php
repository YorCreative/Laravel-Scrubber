<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Closure;
use Illuminate\Support\Collection;
use YorCreative\Scrubber\SecretManager\Providers\SecretProviderInterface;
use YorCreative\Scrubber\SecretManager\Secret;

/**
 * A third-party provider implementing only the original two methods. Its
 * entries come from $entries, which may return anything -- including values
 * that are not a Secret, the way a careless third-party provider could.
 */
class StubSecretProvider implements SecretProviderInterface
{
    /**
     * @var Closure(): array<int, mixed>|null
     */
    public static ?Closure $entries = null;

    public static int $calls = 0;

    public static function reset(): void
    {
        self::$entries = null;
        self::$calls = 0;
    }

    public static function getAllSecrets(): Collection
    {
        self::$calls++;

        return new Collection(self::$entries === null ? [] : (self::$entries)());
    }

    public static function getSpecificSecret(string $key): Secret
    {
        return new Secret($key, 'unused');
    }
}
