<?php

namespace YorCreative\Scrubber\Exceptions;

final class SecretDepthLimitException extends SecretProviderException
{
    /**
     * @param  string  $path  the secret's name, or the Vault directory -- never
     *                        the JSON field names below it, which are
     *                        arbitrary text that may itself be sensitive
     * @param  bool  $undecodable  the JSON decoder refused the whole value, so
     *                             no field of it was loaded, not only the deep ones
     * @param  string|null  $provider  the provider's name, once known
     */
    public function __construct(
        public readonly string $path,
        public readonly int $maxDepth,
        public readonly bool $directory = false,
        public readonly bool $undecodable = false,
        ?string $provider = null
    ) {
        $subject = $directory ? self::directory($path) : self::secret($path);
        $provider = $provider === null ? null : self::safeName($provider);
        $kind = $directory ? 'directory' : 'nesting';
        $detail = match (true) {
            $directory => 'secrets below it were not loaded',
            $undecodable => 'the value could not be decoded, so none of its fields were loaded',
            default => 'deeper values were not loaded',
        };

        // "Vault path" reads better than "directory" for the one provider
        // with directories.
        $named = $directory ? "Vault path '".self::safeName($path)."'" : $subject;
        $from = $provider === null ? '' : " from provider {$provider}";

        parent::__construct("Scrubber: {$named}{$from} exceeds the maximum {$kind} depth of {$maxDepth}; {$detail}");

        $this->describe($provider, $subject, $undecodable ? 'decoder depth limit' : "{$kind} depth limit");
    }

    public function toMetadata(): array
    {
        return [
            ...parent::toMetadata(),
            'depth' => [$this->path, $this->maxDepth, $this->directory, $this->undecodable],
        ];
    }
}
