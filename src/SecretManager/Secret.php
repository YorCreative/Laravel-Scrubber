<?php

namespace YorCreative\Scrubber\SecretManager;

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Config;
use YorCreative\Scrubber\Exceptions\SecretProviderException;

class Secret
{
    protected string $key;

    protected string $variable;

    public function __construct(string $key, #[\SensitiveParameter] string $variable)
    {
        $this->key = $key;
        $this->variable = self::getEncrypter()->encryptString($variable);
    }

    /**
     * The key may be written as Laravel writes APP_KEY: base64, with a
     * "base64:" prefix.
     *
     * @throws SecretProviderException when the key can't be used with the cipher
     */
    private static function getEncrypter(): Encrypter
    {
        $key = Config::get('scrubber.secret_manager.key');
        $cipher = Config::get('scrubber.secret_manager.cipher');

        if (is_string($key) && str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
        }

        if (! is_string($key) || ! is_string($cipher) || ! Encrypter::supported($key, $cipher)) {
            throw (new SecretProviderException('The secret manager key is missing or does not fit its cipher.'))
                ->because('invalid encryption key');
        }

        return new Encrypter($key, $cipher);
    }

    public static function decrypt(string $encryptedSecret): string
    {
        return self::getEncrypter()->decryptString($encryptedSecret);
    }

    public function getVariable(): string
    {
        return $this->variable;
    }

    public function getKey(): string
    {
        return $this->key;
    }
}
