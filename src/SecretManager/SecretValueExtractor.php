<?php

namespace YorCreative\Scrubber\SecretManager;

use Illuminate\Support\Collection;
use YorCreative\Scrubber\Exceptions\SecretDepthLimitException;
use YorCreative\Scrubber\Services\SecretService;

/**
 * Turns a provider's raw secret value into one Secret per scrubbable leaf.
 *
 * Every provider funnels through here, for explicitly configured keys and for
 * wildcard discovery alike, so a JSON secret yields the same set of patterns
 * however it was selected.
 */
class SecretValueExtractor
{
    public const MAX_DEPTH = 10;

    /**
     * PHP's default json_decode() nesting limit. A value deeper than this is
     * refused whole, before fromData() can keep its shallower leaves.
     */
    public const DECODER_MAX_DEPTH = 512;

    /**
     * A non-empty JSON object or array also keeps its original value, whether or
     * not any leaf qualifies: JSON escaping can make the original bytes differ
     * from every leaf, a document of booleans and nulls has no leaf at all, and
     * values past MAX_DEPTH get no pattern of their own, so the original is all
     * that still covers them. Only an empty container ({} or []) loads nothing.
     * Integers too large for PHP are kept as their exact digits.
     */
    public static function fromValue(string $name, string $value): Collection
    {
        // Not empty(): "0" is a value like any other, and min_length decides
        // whether one that short is loaded.
        if ($value === '') {
            return new Collection;
        }

        $decoded = json_decode($value, true, self::DECODER_MAX_DEPTH, JSON_BIGINT_AS_STRING);
        $jsonError = json_last_error();

        // The decoder can reject the document before fromData() gets to enforce
        // MAX_DEPTH. This must follow the same policy, not silently become a
        // plain secret. Continue mode can still redact the original value. The
        // diagnostic names the limit that fired: the decoder's, not MAX_DEPTH.
        if ($jsonError === JSON_ERROR_DEPTH) {
            SecretService::failOrWarn(new SecretDepthLimitException($name, self::DECODER_MAX_DEPTH, undecodable: true));
        }

        if ($jsonError === JSON_ERROR_NONE && is_array($decoded)) {
            // {} and [] (any whitespace) carry nothing, and a pattern for them
            // would redact every empty object or array in log text. Top level
            // only: {"a":{}} is not empty.
            if ($decoded === []) {
                return new Collection;
            }

            $truncated = false;
            $secrets = self::fromData($name, $decoded, 0, $truncated);
            $secrets->push(new Secret($name, $value));

            return $secrets;
        }

        return new Collection([new Secret($name, $value)]);
    }

    /**
     * Flatten structured secret data into dot-named leaves. Non-empty strings
     * and numbers become secrets; booleans and nulls carry nothing to scrub.
     *
     * Anything nested deeper than MAX_DEPTH is not loaded, and that is never
     * silent: in strict mode it is a failure, otherwise a warning naming the
     * secret, while every shallower leaf is still returned.
     *
     * @param  bool  $truncated  set to true when data was cut off at MAX_DEPTH
     *
     * @throws SecretDepthLimitException when data exceeds MAX_DEPTH and
     *                                   continue_on_failure is false
     */
    public static function fromData(string $path, array $data, int $depth = 0, bool &$truncated = false): Collection
    {
        return self::flatten($path, $path, $data, $depth, $truncated);
    }

    /**
     * @param  string  $name  the secret's own name, which the depth diagnostic
     *                        names instead of $path: the field names $path
     *                        adds are arbitrary text, and may be sensitive
     */
    private static function flatten(string $name, string $path, array $data, int $depth, bool &$truncated): Collection
    {
        $secrets = new Collection;

        if ($depth >= self::MAX_DEPTH) {
            if ($data !== []) {
                $truncated = true;
                SecretService::failOrWarn(new SecretDepthLimitException($name, self::MAX_DEPTH));
            }

            return $secrets;
        }

        foreach ($data as $key => $value) {
            $secretPath = $path.'.'.$key;

            if (is_string($value) && $value !== '') {
                $secrets->push(new Secret($secretPath, $value));
            } elseif (is_numeric($value)) {
                $secrets->push(new Secret($secretPath, (string) $value));
            } elseif (is_array($value)) {
                $secrets->push(...self::flatten($name, $secretPath, $value, $depth + 1, $truncated)->all());
            }
        }

        return $secrets;
    }
}
