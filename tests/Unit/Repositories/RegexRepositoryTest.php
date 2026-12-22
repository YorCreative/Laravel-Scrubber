<?php

namespace YorCreative\Scrubber\Tests\Unit\Repositories;

use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('RegexRepository')]
#[Group('Unit')]
class RegexRepositoryTest extends TestCase
{
    public function test_it_can_verify_that_all_regex_patterns_have_testable_counter_parts()
    {
        app(RegexRepository::class)->getRegexCollection()->each(function ($regexClass) {
            $hits = 0;

            $this->assertStringContainsString(
                config('scrubber.redaction'),
                app(RegexRepository::class)->checkAndSanitize($regexClass->getPattern(), config('scrubber.redaction'), $regexClass->getTestableString(), $hits)
            );

            $this->assertEquals(1, $hits);
        });
    }

    public function test_it_can_sanitize_a_string_with_multiple_sensitive_pieces()
    {
        $hits = 0;

        $content = app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString()
            .' something something something '
            .app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString();

        $this->assertStringContainsString(
            config('scrubber.redaction'),
            app(RegexRepository::class)->checkAndSanitize(
                app(RegexRepository::class)->getRegexCollection()->get('google_api')->getPattern(),
                config('scrubber.redaction'),
                $content,
                $hits
            )
        );

        $this->assertEquals(2, $hits);
    }

    public function test_it_can_receive_a_collection()
    {
        $this->assertInstanceOf(Collection::class, app(RegexRepository::class)->getRegexCollection());
    }

    public function test_it_can_check_hits()
    {
        $content = app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString()
            .' something something something '
            .app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString();

        $hits = app(RegexRepository::class)->check(
            app(RegexRepository::class)->getRegexCollection()->get('google_api')->getPattern(),
            $content
        );

        $this->assertEquals(2, $hits);
    }

    public function test_it_handles_patterns_with_tilde_delimiter_safely()
    {
        $hits = 0;
        $content = 'token ~abc~ should be scrubbed';

        $sanitized = app(RegexRepository::class)->checkAndSanitize('~abc~', config('scrubber.redaction'), $content, $hits);

        $this->assertEquals(1, $hits);
        $this->assertStringContainsString(config('scrubber.redaction'), $sanitized);
    }

    public function test_incremental_matches_preserve_global_matching_semantics(): void
    {
        foreach ([
            ['(?:|x)', 'xx'],
            ['\\Gx', 'xx xy'],
            ['prefix\\Ksecret', 'prefixsecret prefixsecret'],
            ['(?=(x))', 'xx'],
            ['(x+)|(y+)', 'xx yy x'],
            ['.', 'éx'],
        ] as [$pattern, $content]) {
            preg_match_all('~'.$pattern.'~Si', $content, $matches, PREG_OFFSET_CAPTURE);
            $expected = [];
            foreach ($matches[0] as [$text, $offset]) {
                if ($text !== '') {
                    $expected[] = [$offset, strlen($text)];
                }
            }
            $this->assertSame($expected, RegexRepository::findMatches($pattern, $content), $pattern);
        }
    }

    public static function literalCases(): array
    {
        return [
            'overlaps itself' => ['abcabc', 'abcabcabc', [[0, 9]]],
            'overlaps itself twice' => ['abcabc', 'xabcabcabcabcy', [[1, 12]]],
            'periodic run' => ['aaaa', 'aaaaaaa', [[0, 7]]],
            'adjacent occurrences stay separate' => ['abc', 'abcabc', [[0, 3], [3, 3]]],
            'separate occurrences' => ['abc', 'abc x abc', [[0, 3], [6, 3]]],
            'case-insensitive overlap' => ['AbcAbc', 'abcABCabc', [[0, 9]]],
            'binary overlap' => ["\xff\x00\xff\x00", "\x01\xff\x00\xff\x00\xff\x00\x01", [[1, 6]]],
            'periodic literal, broken run' => ['abab', 'abababxababab', [[0, 6], [7, 6]]],
            'overlap at a period that is not the smallest' => ['aabaa', 'aabaaabaa', [[0, 9]]],
            'run ending at the end of the value' => ['aa', 'xaaa', [[1, 3]]],
            'no match' => ['abc', 'xyz', []],
            'empty literal' => ['', 'abc', []],
        ];
    }

    #[DataProvider('literalCases')]
    public function test_literal_matches_cover_every_occurrence_and_merge_overlaps(string $literal, string $content, array $expected): void
    {
        $this->assertSame($expected, RegexRepository::findLiteralMatches($literal, $content));
        $this->assertSame(count($expected), RegexRepository::countLiteralMatches($literal, $content));
    }

    public function test_literal_matches_agree_with_a_byte_by_byte_union_of_occurrences(): void
    {
        mt_srand(20261118);

        for ($i = 0; $i < 2000; $i++) {
            $literal = self::randomString(mt_rand(1, 6));
            $content = self::randomString(mt_rand(0, 40));

            $this->assertSame(
                self::naiveLiteralRuns($literal, $content),
                RegexRepository::findLiteralMatches($literal, $content),
                bin2hex($literal).' in '.bin2hex($content)
            );
        }

        // Occurrences far apart, so the search between runs widens its window.
        for ($i = 0; $i < 200; $i++) {
            $literal = self::randomString(mt_rand(1, 6));
            $content = '';

            for ($j = mt_rand(0, 5); $j > 0; $j--) {
                $content .= str_repeat('x', mt_rand(0, 3000)).(mt_rand(0, 1) ? $literal : strtoupper($literal)).(mt_rand(0, 1) ? $literal : '');
            }

            $this->assertSame(self::naiveLiteralRuns($literal, $content), RegexRepository::findLiteralMatches($literal, $content), bin2hex($literal));
        }
    }

    private static function randomString(int $length): string
    {
        $string = '';

        for ($i = 0; $i < $length; $i++) {
            $string .= 'abAB'[mt_rand(0, 3)];
        }

        return $string;
    }

    /**
     * Mark every byte some occurrence covers, then read off the runs: two
     * occurrences sharing a byte join, adjacent ones do not.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private static function naiveLiteralRuns(string $literal, string $content): array
    {
        $length = strlen($literal);
        $runs = [];
        $last = null;

        for ($i = 0; $i + $length <= strlen($content); $i++) {
            if (strcasecmp(substr($content, $i, $length), $literal) !== 0) {
                continue;
            }

            if ($last !== null && $i < $runs[$last][0] + $runs[$last][1]) {
                $runs[$last][1] = $i + $length - $runs[$last][0];
            } else {
                $runs[] = [$i, $length];
                $last = array_key_last($runs);
            }
        }

        return $runs;
    }
}
