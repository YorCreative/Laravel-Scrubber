<?php

namespace YorCreative\Scrubber\Repositories;

use Illuminate\Support\Collection;

class RegexRepository
{
    public function __construct(
        protected Collection $regexCollection
    ) {}

    /**
     * Returns null when the pattern cannot run (compile error, backtrack or
     * recursion limit); preg_last_error_msg() then describes why. The warning
     * PHP raises for a compile error is suppressed: callers act on the null,
     * and an error handler turning it into a logged exception would route the
     * failure back through the scrubber.
     *
     * @deprecated since 3.11.0, to be removed in 4.0. The scrubber no longer
     *             replaces with preg_replace(): it collects spans with
     *             eachMatch() and inserts replacement values literally, so
     *             this method's backreference expansion and order-dependent
     *             output differ from what the scrubber does at runtime.
     */
    public static function checkAndSanitize(#[\SensitiveParameter] string $regex, #[\SensitiveParameter] string $replace, #[\SensitiveParameter] string $content, int &$hits = 0): ?string
    {
        return @preg_replace('~'.str_replace('~', '\\~', $regex).'~Si', $replace, $content, -1, $hits);
    }

    /**
     * Returns false when the pattern cannot run; see checkAndSanitize(). Empty
     * matches are counted too; countMatches() counts what the scrubber, and
     * scrubber:validate, treat as a match.
     */
    public static function check(#[\SensitiveParameter] string $regex, #[\SensitiveParameter] string $content): int|false
    {
        return @preg_match_all('~'.str_replace('~', '\\~', $regex).'~Si', $content);
    }

    /**
     * Call $visit with the byte offset and length of every non-empty match,
     * one at a time, so that none is held in memory. Returns how many there
     * were, or false when the pattern cannot run (see checkAndSanitize()),
     * in which case some may already have been visited.
     *
     * @param  callable(int, int): void  $visit
     */
    public static function eachMatch(#[\SensitiveParameter] string $regex, #[\SensitiveParameter] string $content, callable $visit): int|false
    {
        $count = 0;

        // PCRE invokes the callback one match at a time, so captured text is
        // released immediately. Let PCRE advance through empty matches too,
        // preserving preg_match_all's semantics for alternatives, \G, and \K.
        $result = @preg_replace_callback(
            '~'.str_replace('~', '\\~', $regex).'~Si',
            static function (array $match) use ($visit, &$count): string {
                [$text, $offset] = $match[0];

                if ($text !== '') {
                    $count++;
                    $visit($offset, strlen($text));
                }

                return '';
            },
            $content,
            -1,
            $replaced,
            PREG_OFFSET_CAPTURE
        );

        return $result === null ? false : $count;
    }

    /**
     * eachMatch() for a literal, whose overlapping occurrences are one match
     * (see findLiteralMatches()).
     *
     * @param  callable(int, int): void  $visit
     */
    public static function eachLiteralMatch(#[\SensitiveParameter] string $literal, #[\SensitiveParameter] string $content, callable $visit): int
    {
        $first = self::firstLiteralOccurrence($literal, $content);

        if ($first === false) {
            return 0;
        }

        $count = 0;

        foreach (self::literalRuns($literal, $content, $first) as [$offset, $length]) {
            $count++;
            $visit($offset, $length);
        }

        return $count;
    }

    /**
     * Count the matches findMatches() would return, without holding them in
     * memory: an empty match isn't one. Returns false when the pattern cannot
     * run; see checkAndSanitize().
     */
    public static function countMatches(#[\SensitiveParameter] string $regex, #[\SensitiveParameter] string $content): int|false
    {
        return self::eachMatch($regex, $content, static function (): void {});
    }

    /**
     * Count the matches findLiteralMatches() would return, without holding
     * them in memory.
     */
    public static function countLiteralMatches(#[\SensitiveParameter] string $literal, #[\SensitiveParameter] string $content): int
    {
        return self::eachLiteralMatch($literal, $content, static function (): void {});
    }

    /**
     * Every ASCII case-insensitive occurrence of a literal, as [byte offset,
     * byte length]. Occurrences that overlap -- "abcabc" twice in "abcabcabc"
     * -- are one match covering all of them; adjacent ones stay separate.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public static function findLiteralMatches(#[\SensitiveParameter] string $literal, #[\SensitiveParameter] string $content): array
    {
        $spans = [];
        self::eachLiteralMatch($literal, $content, static function (int $offset, int $length) use (&$spans): void {
            $spans[] = [$offset, $length];
        });

        return $spans;
    }

    /**
     * Most values hold no occurrence, which one stripos() call settles.
     */
    private static function firstLiteralOccurrence(#[\SensitiveParameter] string $literal, #[\SensitiveParameter] string $content): int|false
    {
        return $literal === '' ? false : stripos($content, $literal);
    }

    /**
     * Find every occurrence, joining overlapping ones into runs.
     *
     * Between runs, the next occurrence is found with stripos() (see
     * nextLiteralOccurrence()), one search per run. Within a run no substring
     * search is made: two overlapping occurrences start q bytes apart, q less
     * than the literal's length, and q is then a period of the literal. So
     * after each occurrence only the shifts that are periods are checked,
     * smallest first, with substr_compare() on lowercased copies
     * (strtolower() folds ASCII case as stripos() does, since PHP 8.2).
     *
     * When the smallest period p is at most half the length, a run is
     * extended a period at a time by comparing only the p bytes past its
     * end. Once that fails, only periods over length - p remain to check: a
     * smaller one would be a multiple of p (Fine-Wilf theorem) and imply an
     * occurrence p bytes on. Without this a long periodic literal in a long
     * run of itself would be compared in full at every byte.
     *
     * @return \Generator<int, array{0: int, 1: int}>
     */
    private static function literalRuns(#[\SensitiveParameter] string $literal, #[\SensitiveParameter] string $content, int $found): \Generator
    {
        $length = strlen($literal);
        $lowerLiteral = strtolower($literal);
        $lowerContent = strtolower($content);
        $contentLength = strlen($content);
        $periods = self::periods($lowerLiteral);
        $period = $periods[0] ?? $length;
        $periodic = 2 * $period <= $length;
        $tail = substr($lowerLiteral, $length - $period);

        if ($periodic) {
            $periods = array_values(array_filter($periods, fn (int $q) => $q > $length - $period));
        }

        do {
            $start = $found;

            while (true) {
                if ($periodic) {
                    while ($found + $length + $period <= $contentLength && substr_compare($lowerContent, $tail, $found + $length, $period) === 0) {
                        $found += $period;
                    }
                }

                $next = null;

                foreach ($periods as $shift) {
                    if ($found + $shift + $length > $contentLength) {
                        break;
                    }

                    if (substr_compare($lowerContent, $lowerLiteral, $found + $shift, $length) === 0) {
                        $next = $found + $shift;

                        break;
                    }
                }

                if ($next === null) {
                    break;
                }

                $found = $next;
            }

            $end = $found + $length;

            yield [$start, $end - $start];
        } while (($found = self::nextLiteralOccurrence($literal, $content, $end)) !== false);
    }

    /**
     * The first occurrence starting at or after $offset. stripos() looks for
     * both cases of the literal's first byte as far as the end of the value on
     * every call, so with many runs, one call each, it would cost time in the
     * value's length per run. It is given a window instead, doubled until an
     * occurrence is found, which costs time in the distance searched.
     */
    private static function nextLiteralOccurrence(#[\SensitiveParameter] string $literal, #[\SensitiveParameter] string $content, int $offset): int|false
    {
        $length = strlen($literal);
        $contentLength = strlen($content);
        $window = max(256, $length);

        while ($offset + $length <= $contentLength) {
            $found = stripos(substr($content, $offset, $window + $length - 1), $literal);

            if ($found !== false) {
                return $offset + $found;
            }

            $offset += $window;
            $window *= 2;
        }

        return false;
    }

    /**
     * Every period of a string shorter than the string itself, smallest
     * first: the string's length less each of its proper borders, read off
     * the KMP failure function.
     *
     * @return array<int, int>
     */
    private static function periods(#[\SensitiveParameter] string $string): array
    {
        $length = strlen($string);
        $border = array_fill(0, $length, 0);

        for ($i = 1, $k = 0; $i < $length; $i++) {
            while ($k > 0 && $string[$i] !== $string[$k]) {
                $k = $border[$k - 1];
            }

            if ($string[$i] === $string[$k]) {
                $k++;
            }

            $border[$i] = $k;
        }

        $periods = [];

        for ($k = $border[$length - 1]; $k > 0; $k = $border[$k - 1]) {
            $periods[] = $length - $k;
        }

        return $periods;
    }

    /**
     * Every non-empty match, as [byte offset, byte length]. Returns null when
     * the pattern cannot run; see checkAndSanitize().
     *
     * @return array<int, array{0: int, 1: int}>|null
     */
    public static function findMatches(#[\SensitiveParameter] string $regex, #[\SensitiveParameter] string $content): ?array
    {
        $spans = [];
        $count = self::eachMatch($regex, $content, static function (int $offset, int $length) use (&$spans): void {
            $spans[] = [$offset, $length];
        });

        return $count === false ? null : $spans;
    }

    public function getRegexCollection(): Collection
    {
        return $this->regexCollection;
    }
}
