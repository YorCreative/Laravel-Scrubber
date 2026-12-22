<?php

namespace YorCreative\Scrubber\Strategies\RegexLoader\Loaders;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Interfaces\RegexCollectionInterface;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\RegexLoader\LoaderInterface;

class SecretLoader implements LoaderInterface
{
    public function canLoad(): bool
    {
        return SecretService::isEnabled();
    }

    /**
     * Set while secrets are being loaded. The regex repository is usually first
     * built inside a log processor, so anything logged meanwhile re-enters the
     * scrubber before the secrets are known. The scrubber fails closed on such
     * a record rather than build a repository without them, and the package's
     * own warnings are held until loading ends (SecretService::warn()). A
     * nested build of the repository skips secrets instead of loading -- and
     * failing, and logging -- all over again.
     */
    private static bool $loading = false;

    public static function isLoading(): bool
    {
        return self::$loading;
    }

    /**
     * The last strict failure persists across requests/jobs in queue and Octane
     * workers, including Laravel container rebuilds. PHP-FPM resets userland statics
     * between requests even when the same worker process handles both.
     *
     * Only safe metadata is kept (SecretProviderException::toMetadata()),
     * never the exception object: its trace holds the arguments of the frames
     * it was raised through, which in a long-lived worker belong to another
     * request and may include the content that was being scrubbed.
     */
    private static ?int $failedAt = null;

    /**
     * @var array<string, mixed>|null
     */
    private static ?array $failure = null;

    /**
     * How often a strict-mode failure is written to error_log, in seconds.
     */
    private const REPORT_INTERVAL = 60;

    private static ?int $reportedAt = null;

    /**
     * Forget a previous strict-mode failure, so the next load asks the
     * providers again and reports what it finds.
     */
    public static function resetBackoff(): void
    {
        self::$failedAt = null;
        self::$failure = null;
        self::$reportedAt = null;
    }

    /**
     * Register every enabled provider's secrets. Each provider, and each entry
     * it returns, is its own failure boundary: in continue mode a failing one
     * is warned about and the rest still load; in strict mode the first
     * failure throws a safe SecretProviderException and nothing is
     * registered, so no repository is built with secrets missing.
     */
    public function load(Collection &$regexCollection): void
    {
        if (self::$loading) {
            return;
        }

        $this->failIfBackingOff();

        self::$loading = true;

        // Patterns are added to a copy, which replaces the caller's collection
        // only once loading is over.
        $patterns = new Collection($regexCollection->all());

        try {
            foreach (SecretService::getEnabledProviders() as $provider) {
                self::registerProvider($provider, $patterns);
            }

            $regexCollection = $patterns;
            self::$failedAt = null;
            self::$failure = null;
        } catch (\Throwable $e) {
            $failure = SecretProviderException::fromThrowable(null, $e);

            if (! SecretService::continueOnFailure()) {
                self::$failedAt = now()->getTimestamp();
                self::$failure = $failure->toMetadata();
                SecretService::discardWarnings();
                self::reportFailure($failure);

                throw $failure;
            }

            // Not a provider's or an entry's failure, which never get here in
            // continue mode; keep what did register.
            $regexCollection = $patterns;
            SecretService::warn($failure->getMessage());
        } finally {
            self::$loading = false;
        }
    }

    /**
     * Say in PHP's error_log that secrets failed to load. The exception may
     * never be seen: it usually surfaces in a log call, and Laravel reports an
     * exception by logging it, which fails the same way.
     */
    private static function reportFailure(SecretProviderException $failure): void
    {
        $now = now()->getTimestamp();

        if (self::$reportedAt !== null && $now - self::$reportedAt < self::REPORT_INTERVAL) {
            return;
        }

        self::$reportedAt = $now;

        error_log('[laravel-scrubber] '.$failure->getMessage());
    }

    /**
     * Check, decrypt and register one provider's entries, one at a time. An
     * entry is reported by its position, never its name: a secret's name
     * carries the JSON field names of its value, which are arbitrary text.
     *
     * @throws SecretProviderException in strict mode
     */
    protected static function registerProvider(string $provider, Collection $patterns): void
    {
        $name = SecretService::providerName($provider);
        $position = 0;

        foreach (SecretService::loadProviderSecrets($provider) as $entry) {
            $position++;

            try {
                if (! $entry instanceof Secret) {
                    throw SecretProviderException::failure($name, 'not a Secret ('.get_debug_type($entry).')', SecretProviderException::entry($position));
                }

                $entry = self::withoutTrailingNewline($entry);

                if (self::isScrubbable($entry)) {
                    $patterns->put(self::uniqueKeyFor($entry, $patterns), self::generateRegexClassForSecret($entry));
                }
            } catch (\Throwable $e) {
                SecretService::failOrWarn(SecretProviderException::fromThrowable($name, $e, SecretProviderException::entry($position)));
            }
        }
    }

    /**
     * In strict mode the repository is rebuilt on every use until secrets load,
     * so a provider outage would otherwise mean one provider request per log
     * call. For secret_manager.retry_after seconds after a failure, keep
     * failing closed without asking the provider again.
     *
     * The exception names the original failure, rebuilt from its metadata for
     * this call and attached as the previous exception.
     *
     * @throws SecretProviderException
     */
    private function failIfBackingOff(): void
    {
        if (SecretService::continueOnFailure()) {
            return;
        }

        if (self::$failedAt === null || self::$failure === null) {
            return;
        }

        $retryAfter = (int) Config::get('scrubber.secret_manager.retry_after', 30);
        $elapsed = now()->getTimestamp() - self::$failedAt;

        if ($elapsed < $retryAfter) {
            $diagnostic = SecretProviderException::fromMetadata(self::$failure);
            $reason = preg_replace('/^Scrubber: /', '', $diagnostic->getMessage());

            throw new SecretProviderException(
                "Scrubber: secrets failed to load {$elapsed}s ago ({$reason}); the provider is retried after {$retryAfter}s",
                0,
                $diagnostic
            );
        }
    }

    /**
     * A value written with echo or read from a file often ends in a newline
     * the application strips before using it. Matching the value without it
     * covers both forms.
     */
    protected static function withoutTrailingNewline(Secret $secret): Secret
    {
        $value = Secret::decrypt($secret->getVariable());
        $trimmed = rtrim($value, "\r\n");

        return $trimmed === $value ? $secret : new Secret($secret->getKey(), $trimmed);
    }

    /**
     * An empty value would become a pattern matching between every character,
     * a blank one would redact every space, and a very short one (a port, a
     * TTL, an environment name) redacts that text everywhere it appears.
     * secret_manager.min_length decides how short is too short.
     */
    protected static function isScrubbable(Secret $secret): bool
    {
        $value = Secret::decrypt($secret->getVariable());
        $minLength = (int) Config::get('scrubber.secret_manager.min_length', 0);

        return trim($value) !== '' && ($minLength <= 0 || mb_strlen($value) >= $minLength);
    }

    /**
     * Secret names are not unique: two providers can both expose "app.token",
     * GitLab repeats a key across environment scopes, and a secret may share a
     * name with a built-in pattern such as "google_api". Namespace the key like
     * ConfigLoader's "config::" entries and number repeats, so no secret ever
     * replaces another pattern in the collection.
     */
    protected static function uniqueKeyFor(Secret $secret, Collection $regexCollection): string
    {
        $base = 'secret::'.$secret->getKey();
        $key = $base;

        for ($n = 2; $regexCollection->has($key); $n++) {
            $key = $base.'#'.$n;
        }

        return $key;
    }

    protected static function generateRegexClassForSecret(Secret $secret): RegexCollectionInterface
    {
        $class = new class implements RegexCollectionInterface
        {
            public string $pattern;

            public function isSecret(): bool
            {
                return true;
            }

            public function getPattern(): string
            {
                return $this->pattern;
            }

            public function getTestableString(): string
            {
                return Secret::decrypt($this->pattern);
            }

            public function getReplacementValue(): ?string
            {
                return null;
            }

            public function setPattern(string $encryptedSecret)
            {
                $this->pattern = $encryptedSecret;
            }
        };

        $class->setPattern($secret->getVariable());

        return $class;
    }
}
