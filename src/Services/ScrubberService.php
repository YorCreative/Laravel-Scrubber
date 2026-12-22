<?php

namespace YorCreative\Scrubber\Services;

use Carbon\Carbon;
use Monolog\LogRecord;
use YorCreative\Scrubber\Events\SensitiveDataDetected;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Interfaces\LiteralPatternInterface;
use YorCreative\Scrubber\Interfaces\RegexCollectionInterface;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\SecretLoader;
use YorCreative\Scrubber\Support\RedactionMask;
use YorCreative\Scrubber\Support\ScrubberState;

class ScrubberService
{
    /**
     * How often a pattern's failure is reported again, in seconds.
     */
    protected const FAILURE_REPORT_INTERVAL = 3600;

    /**
     * When each failure was last reported in this process, by pattern key or
     * by the subject and class of an error inside the scrubber. Process-wide
     * on purpose, unlike the statistics and event context (ScrubberState): a
     * long-lived worker reports a failure once an hour, not once per job or
     * request.
     *
     * @var array<string, int>
     */
    protected static array $reportedFailures = [];

    /**
     * Secrets decrypted during the current withDecryptedSecrets() call, by
     * ciphertext; null outside one.
     *
     * @var array<string, string>|null
     */
    private static ?array $decrypted = null;

    /**
     * Forget which failures were reported, so they are reported again.
     */
    public static function resetPatternFailures(): void
    {
        self::$reportedFailures = [];
    }

    /**
     * The statistics and event context of the current request or job.
     *
     * Resolved on every call and never cached, so it is always the current
     * scope's instance. If ScrubberState is not bound (the service provider
     * did not register), the container deliberately builds a fresh instance
     * each time: statistics are then not kept, but nothing fails. Do not
     * cache that instance either.
     */
    private static function state(): ScrubberState
    {
        return app(ScrubberState::class);
    }

    /**
     * Set the context SensitiveDataDetected events carry, for the rest of the
     * current request or job.
     */
    public static function setContext(string $context): void
    {
        self::state()->setContext($context);
    }

    /**
     * Run $callback with events carrying $context, then restore the context
     * that was set before, even when it throws. Calls nest: a record logged
     * by an event listener while another is scrubbed leaves the outer
     * record's context in place.
     *
     * @internal
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withContext(string $context, callable $callback): mixed
    {
        // Restored on the same object, should the scope be reset meanwhile.
        $state = self::state();
        $previous = $state->setContext($context);

        try {
            return $callback();
        } finally {
            $state->setContext($previous);
        }
    }

    /**
     * Run $callback decrypting each secret at most once, for a call that
     * scrubs many strings against the same secrets. The plaintext is dropped
     * when the outermost call returns or throws.
     *
     * @internal
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withDecryptedSecrets(callable $callback): mixed
    {
        if (self::$decrypted !== null) {
            return $callback();
        }

        self::$decrypted = [];

        try {
            return $callback();
        } finally {
            self::$decrypted = null;
        }
    }

    private static function decryptSecret(string $ciphertext): string
    {
        if (self::$decrypted === null) {
            return Secret::decrypt($ciphertext);
        }

        return self::$decrypted[$ciphertext] ??= Secret::decrypt($ciphertext);
    }

    public static function encodeRecord(mixed $record): string
    {
        if (is_array($record)) {
            $json = json_encode($record);

            return $json === false ? '' : $json;
        }

        // Ensure non-array inputs are strings
        return (string) $record;
    }

    public static function decodeRecord(mixed $scrubbedContent): mixed
    {
        if ($scrubbedContent instanceof LogRecord) {
            return $scrubbedContent;
        }

        if (! is_array($scrubbedContent)) {
            $scrubbedContent = json_decode($scrubbedContent, true);
        }

        if (! is_array($scrubbedContent)) {
            return $scrubbedContent;
        }

        // set datetime back to  DateTimeInterface for papertrail specifically.
        if (isset($scrubbedContent['datetime'])) {
            $datetime = match (true) {
                is_array($scrubbedContent['datetime']) => $scrubbedContent['datetime']['date'],
                default => Carbon::parse($scrubbedContent['datetime'])
            };

            $scrubbedContent['datetime'] = $datetime;
        }

        return $scrubbedContent;
    }

    /**
     * Resolve the regex pattern for a regex collection entry.
     *
     * Secrets are held as ciphertext and decrypted here. The resulting plaintext is
     * quoted so a secret containing regex metacharacters is matched literally rather
     * than being interpreted as a pattern. No delimiter is passed to preg_quote()
     * because RegexRepository escapes the tilde delimiter itself; passing it here
     * would double-escape and corrupt the pattern.
     */
    public static function resolvePattern(RegexCollectionInterface $regexClass): string
    {
        return $regexClass->isSecret()
            ? preg_quote(Secret::decrypt($regexClass->getPattern()))
            : $regexClass->getPattern();
    }

    /**
     * The text a pattern searches for, when it is one: a secret, decrypted, or
     * a config value. Null for a regular expression.
     *
     * @internal
     */
    public static function literalOf(RegexCollectionInterface $regexClass): ?string
    {
        return match (true) {
            $regexClass->isSecret() => self::decryptSecret($regexClass->getPattern()),
            $regexClass instanceof LiteralPatternInterface => $regexClass->getLiteral(),
            default => null,
        };
    }

    /**
     * How each pattern is named in a diagnostic: by its collection key, cleaned
     * of control characters, or as "secret #N" for the Nth secret. A secret's
     * key carries its name and the JSON field names of its value -- arbitrary
     * text -- so it is never written. Numbering follows the repository's
     * order, so the error log and scrubber:validate name a secret alike. A
     * pattern that cannot say whether it is a secret is named by position.
     *
     * @internal
     *
     * @param  iterable<int|string, RegexCollectionInterface>  $collection
     * @return array<int|string, string>
     */
    public static function patternLabels(iterable $collection): array
    {
        $labels = [];
        $position = 0;
        $secrets = 0;

        foreach ($collection as $identifier => $regexClass) {
            $position++;

            try {
                $isSecret = $regexClass->isSecret();
            } catch (\Throwable) {
                $labels[$identifier] = 'pattern #'.$position;

                continue;
            }

            $labels[$identifier] = $isSecret
                ? 'secret #'.++$secrets
                : SecretProviderException::safeName((string) $identifier);
        }

        return $labels;
    }

    /**
     * A failure's class, as a diagnostic may carry it: never the message,
     * which can hold the data that failed, and without the NUL byte and file
     * path an anonymous class's name holds.
     *
     * @internal
     */
    public static function failureClass(\Throwable $failure): string
    {
        return SecretProviderException::safeName(get_debug_type($failure));
    }

    /**
     * Redact every loaded pattern's matches, failing closed.
     *
     * A pattern that cannot run -- it does not compile, it exhausts the PCRE
     * backtrack or recursion limit, or its secret no longer decrypts -- has not
     * redacted what it was meant to, so the content cannot be known to be safe.
     * The whole value is replaced with the redaction marker instead of being
     * passed through. So is a value scrubbed while secrets are still loading,
     * before the patterns that would redact them exist.
     */
    public static function autoSanitize(#[\SensitiveParameter] string &$jsonContent): void
    {
        $result = self::scan($jsonContent);

        if (isset($result['failed']) || isset($result['loading'])) {
            $jsonContent = config('scrubber.redaction');

            if (isset($result['failed'])) {
                self::reportPatternFailure(...$result['failed']);
            }

            return;
        }

        $jsonContent = $result['scrubbed'];

        foreach ($result['hits'] as $patternName => $hits) {
            self::recordHits($patternName, $hits);
        }
    }

    /**
     * Find every pattern's matches in the original content, then redact the
     * union of them. A failure is reported as [the pattern's label (see
     * patternLabels()), the error].
     *
     * A pattern that checks its boundaries doesn't see a credential glued to
     * another match, or one whose start another match took. When anything
     * matched, the patterns are therefore tried again, each with the matches of those before it blanked
     * out: in order, then in reverse, since a loose pattern may match part of
     * what a later one matches whole, and last with everything found so far
     * blanked from the start.
     *
     * @return array{scrubbed: string, hits: array<string, int>}|array{failed: array{0: string, 1: string}}|array{loading: true}
     */
    protected static function scan(#[\SensitiveParameter] string $content): array
    {
        // Something logged while secrets load (see SecretLoader::$loading).
        // Building the repository now would leave the secrets out of it.
        if (SecretLoader::isLoading()) {
            return ['loading' => true];
        }

        return self::withDecryptedSecrets(static function () use ($content): array {
            $mask = new RedactionMask($content, config('scrubber.redaction'));
            $hits = [];

            $collection = app(RegexRepository::class)->getRegexCollection();
            $failed = self::collectMatches($collection, $collection, $content, $mask, $hits, blank: false);

            if ($failed === null && $hits !== []) {
                $failed = self::collectMatches($collection, $collection, $content, $mask, $hits)
                    ?? self::collectMatches($collection, $collection->reverse(), $content, $mask, $hits)
                    ?? self::collectMatches($collection, $collection, $mask->blanked(), $mask, $hits);
            }

            return $failed === null ? ['scrubbed' => $mask->render(), 'hits' => $hits] : ['failed' => $failed];
        });
    }

    /**
     * Try every pattern once on $text, whose offsets are the content's, adding
     * to the mask and the hits what it doesn't cover yet; or, without $blank,
     * everything. With $blank, each pattern's matches are blanked out for the
     * patterns after it.
     *
     * @param  iterable<int|string, RegexCollectionInterface>  $collection  for naming a pattern that fails
     * @param  iterable<int|string, RegexCollectionInterface>  $patterns  the same, in the order to try them
     * @param  array<string, int>  $hits
     * @return array{0: string, 1: string}|null the failure, see scan()
     */
    private static function collectMatches(iterable $collection, iterable $patterns, #[\SensitiveParameter] string $text, RedactionMask $mask, array &$hits, bool $blank = true): ?array
    {
        $defaultRedaction = config('scrubber.redaction');
        $seen = [];

        foreach ($patterns as $identifier => $regexClass) {
            // Everything a pattern contributes -- its secret, its matches and
            // its replacement value, which a custom class may compute -- is
            // resolved inside its failure boundary.
            try {
                $replacement = null;
                $count = 0;
                $redact = static function (int $offset, int $length) use ($mask, $regexClass, $defaultRedaction, $blank, &$text, &$replacement, &$count): void {
                    if ($blank) {
                        RedactionMask::blank($text, $offset, $length);

                        if ($mask->covers($offset, $length)) {
                            return;
                        }
                    }

                    $replacement ??= (method_exists($regexClass, 'getReplacementValue') ? $regexClass->getReplacementValue() : null) ?? $defaultRedaction;
                    $mask->add($offset, $length, $replacement);
                    $count++;
                };

                $literal = self::literalOf($regexClass);

                if ($literal !== null) {
                    // Several secrets can hold one value ("production"). It
                    // is one thing to redact, and one hit.
                    $value = strtolower($literal);

                    if (isset($seen[$value])) {
                        continue;
                    }

                    $seen[$value] = true;
                    $ran = RegexRepository::eachLiteralMatch($literal, $text, $redact);
                } else {
                    $ran = RegexRepository::eachMatch(self::resolvePattern($regexClass), $text, $redact);
                }

                $error = $ran === false ? preg_last_error_msg() : null;
            } catch (\Throwable $e) {
                // The class only: a message can carry the data that failed.
                $error = self::failureClass($e);
            }

            if ($error !== null) {
                return [self::patternLabels($collection)[$identifier], $error];
            }

            if ($count > 0) {
                $patternName = class_basename($regexClass);
                $hits[$patternName] = ($hits[$patternName] ?? 0) + $count;
            }
        }

        return null;
    }

    /**
     * Tell the operator a pattern failed, at most once an hour per pattern, so
     * a long-lived worker keeps saying so without flooding the log.
     *
     * Only the pattern's label (see patternLabels()) and the error -- a fixed
     * phrase or an exception class -- are written: never the pattern, which
     * for a secret is its plaintext, nor a secret's key, nor the content. The report
     * goes to PHP's error_log rather than a Laravel logger: the scrubber usually
     * runs inside a log processor, and logging from there would send the report
     * back through the failing pattern.
     */
    protected static function reportPatternFailure(string $label, string $error): void
    {
        if (! self::shouldReport('pattern:'.$label)) {
            return;
        }

        error_log(sprintf(
            '[laravel-scrubber] Pattern "%s" failed (%s); the affected value was replaced with the redaction marker.',
            SecretProviderException::safeName($label),
            SecretProviderException::safeName($error)
        ));
    }

    /**
     * Tell the operator that scrubbing failed for a reason that is not a
     * pattern's -- an error inside the scrubber itself -- with the same
     * cadence as pattern failures, so a fail-closed value never goes
     * unexplained. Only the exception class is written, never the content.
     *
     * @param  string  $subject  what was being scrubbed, e.g. "array value"
     * @param  string  $error  the exception class
     */
    public static function reportUnexpectedFailure(string $subject, string $error): void
    {
        if (! self::shouldReport('unexpected:'.$subject.':'.$error)) {
            return;
        }

        error_log(sprintf(
            '[laravel-scrubber] Scrubbing an %s failed (%s); it was replaced with the redaction marker.',
            SecretProviderException::safeName($subject),
            SecretProviderException::safeName($error)
        ));
    }

    /**
     * Whether $key was last reported more than FAILURE_REPORT_INTERVAL ago,
     * recording now as its last report when so.
     */
    private static function shouldReport(string $key): bool
    {
        $now = now()->getTimestamp();

        if (isset(self::$reportedFailures[$key]) && $now - self::$reportedFailures[$key] < self::FAILURE_REPORT_INTERVAL) {
            return false;
        }

        self::$reportedFailures[$key] = $now;

        return true;
    }

    protected static function recordHits(string $patternName, int $hits): void
    {
        $state = self::state();
        $state->recordHits($patternName, $hits);

        if (config('scrubber.events.enabled', false)) {
            try {
                SensitiveDataDetected::dispatch($patternName, $hits, $state->context());
            } catch (\Throwable) {
                // The content is already redacted; a failing listener must
                // neither undo that nor be mistaken for a pattern failure.
            }
        }
    }

    /**
     * Test content against all patterns without modifying stats.
     *
     * @return array{matched: bool, patterns: array<string, int>, scrubbed: string}
     */
    public static function testContent(string $content): array
    {
        $result = self::scan($content);

        if (isset($result['failed']) || isset($result['loading'])) {
            if (isset($result['failed'])) {
                self::reportPatternFailure(...$result['failed']);
            }

            // Fail closed, as autoSanitize() does. Reported as matched, so a
            // caller deciding on "matched" never falls back to the original.
            return ['matched' => true, 'patterns' => [], 'scrubbed' => config('scrubber.redaction')];
        }

        return [
            'matched' => $result['hits'] !== [],
            'patterns' => $result['hits'],
            'scrubbed' => $result['scrubbed'],
        ];
    }

    /**
     * Get scrubbing statistics for the current request or job. A queue worker
     * starts each job, and Octane each request, with empty statistics.
     *
     * @return array{total_scrubs: int, patterns_matched: array<string, int>}
     */
    public static function getStats(): array
    {
        return self::state()->stats();
    }

    /**
     * Reset the current request's or job's scrubbing statistics.
     */
    public static function resetStats(): void
    {
        self::state()->resetStats();
    }

    /**
     * Reset the current request's or job's scrubbing context to "manual".
     */
    public static function resetContext(): void
    {
        self::state()->setContext(ScrubberState::MANUAL);
    }

    public static function getRegexRepository(): RegexRepository
    {
        return app()->get(RegexRepository::class);
    }
}
