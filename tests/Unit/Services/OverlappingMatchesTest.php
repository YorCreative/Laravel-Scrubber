<?php

namespace YorCreative\Scrubber\Tests\Unit\Services;

use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Interfaces\RegexCollectionInterface;
use YorCreative\Scrubber\RegexCollection\EmailAddress;
use YorCreative\Scrubber\RegexCollection\OpenAiApiKey;
use YorCreative\Scrubber\RegexCollection\VisaCreditCard;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Patterns that match overlapping text. Whichever pattern comes first, the
 * whole of every match is redacted.
 */
#[Group('ScrubberService')]
#[Group('Unit')]
class OverlappingMatchesTest extends TestCase
{
    private function useCollection(array $patterns): void
    {
        app()->instance(RegexRepository::class, new RegexRepository(collect($patterns)));
    }

    private function secret(string $value): RegexCollectionInterface
    {
        return $this->pattern((new Secret('test', $value))->getVariable(), secret: true);
    }

    private function pattern(string $pattern, bool $secret = false, ?string $replacement = null): RegexCollectionInterface
    {
        return new class($pattern, $secret, $replacement) implements RegexCollectionInterface
        {
            public function __construct(private string $pattern, private bool $secret, private ?string $replacement) {}

            public function isSecret(): bool
            {
                return $this->secret;
            }

            public function getPattern(): string
            {
                return $this->pattern;
            }

            public function getTestableString(): string
            {
                return '';
            }

            public function getReplacementValue(): ?string
            {
                return $this->replacement;
            }
        };
    }

    public function test_a_shorter_secret_inside_a_longer_one_does_not_expose_the_rest(): void
    {
        $this->useCollection([
            'secret::db.username' => $this->secret('svc_app'),
            'secret::db.password' => $this->secret('svc_app_S3cretTail'),
        ]);

        $this->assertSame('login **redacted**', Scrubber::processMessage('login svc_app_S3cretTail'));
    }

    public function test_a_builtin_match_inside_a_secret_does_not_expose_the_rest(): void
    {
        $this->useCollection([
            'email_address' => new EmailAddress,
            'secret::smtp' => $this->secret('ops@example.com:Hunter2Pass-9'),
        ]);

        $this->assertSame('cred **redacted**', Scrubber::processMessage('cred ops@example.com:Hunter2Pass-9'));
    }

    public function test_a_short_secret_inside_a_builtin_match_does_not_expose_the_rest(): void
    {
        $this->useCollection([
            'secret::db.pool' => $this->secret('2'),
            'visa_credit_card' => new VisaCreditCard,
        ]);

        $this->assertSame('card **redacted**', Scrubber::processMessage('card 4242424242424242'));
    }

    public function test_separate_matches_keep_their_own_replacement(): void
    {
        $this->useCollection([
            'masked' => $this->pattern('mask-me-\d+', replacement: '[MASKED]'),
            'secret::token' => $this->secret('token-1234'),
        ]);

        $this->assertSame('[MASKED] and **redacted**', Scrubber::processMessage('mask-me-42 and token-1234'));
    }

    public function test_a_replacement_value_is_inserted_literally(): void
    {
        $this->useCollection(['masked' => $this->pattern('mask-me-\d+', replacement: '[$0]')]);

        $this->assertSame('value [$0]', Scrubber::processMessage('value mask-me-42'));
    }

    public function test_a_pattern_that_can_match_nothing_does_not_insert_markers(): void
    {
        $this->useCollection(['optional' => $this->pattern('x*')]);

        $this->assertSame('abc', Scrubber::processMessage('abc'));
    }

    public function test_a_literal_overlapping_itself_is_redacted_whole(): void
    {
        $this->useCollection(['secret::token' => $this->secret('abcabc')]);

        $this->assertSame('x **redacted** y', Scrubber::processMessage('x abcabcabc y'));
    }

    public function test_a_periodic_literal_run_is_redacted_whole(): void
    {
        $this->useCollection(['secret::token' => $this->secret('aaaa')]);

        $this->assertSame('x**redacted**y', Scrubber::processMessage('xaaaaaaay'));
    }

    public function test_a_binary_literal_overlapping_itself_is_redacted_whole(): void
    {
        $this->useCollection(['secret::token' => $this->secret("\xff\x00\xff\x00")]);

        $this->assertSame("\x01**redacted**\x01", Scrubber::processMessage("\x01\xff\x00\xff\x00\xff\x00\x01"));
    }

    public function test_adjacent_literal_occurrences_keep_their_own_markers(): void
    {
        $this->useCollection(['secret::token' => $this->secret('abcd')]);

        $this->assertSame('**redacted****redacted**', Scrubber::processMessage('abcdabcd'));
    }

    public function test_adjacent_regex_matches_keep_their_own_replacements(): void
    {
        $this->useCollection([
            'left' => $this->pattern('left-\d+', replacement: '[L]'),
            'right' => $this->pattern('right-\d+', replacement: '[R]'),
        ]);

        $this->assertSame('[L][R]', Scrubber::processMessage('left-1right-2'));
    }

    public function test_overlapping_matches_with_conflicting_replacements_get_the_default_marker(): void
    {
        $this->useCollection([
            'masked' => $this->pattern('mask-\d+', replacement: '[MASKED]'),
            'tail' => $this->pattern('\d+-tail', replacement: '[TAIL]'),
        ]);

        $this->assertSame('value **redacted** end', Scrubber::processMessage('value mask-42-tail end'));
    }

    public function test_overlapping_matches_with_the_same_replacement_keep_it(): void
    {
        $this->useCollection([
            'masked' => $this->pattern('mask-\d+', replacement: '[MASKED]'),
            'tail' => $this->pattern('\d+-tail', replacement: '[MASKED]'),
        ]);

        $this->assertSame('value [MASKED] end', Scrubber::processMessage('value mask-42-tail end'));
    }

    public function test_stats_and_test_report_count_a_self_overlapping_run_once(): void
    {
        $secret = $this->secret('abcabc');
        $this->useCollection(['secret::token' => $secret]);
        Scrubber::resetStats();

        $content = 'abcabcabc and abcabc';
        $tested = Scrubber::test($content);
        Scrubber::processMessage($content);

        $name = class_basename($secret);
        $this->assertSame([$name => 2], $tested['patterns']);
        $this->assertSame('**redacted** and **redacted**', $tested['scrubbed']);
        $this->assertSame(['total_scrubs' => 2, 'patterns_matched' => [$name => 2]], Scrubber::getStats());
    }

    /**
     * A pattern's boundary check sees the neighbouring credential as part of
     * a longer word until that credential is out of the way.
     */
    public function test_a_credential_glued_to_another_match_is_redacted(): void
    {
        $this->useCollection([
            'word' => $this->pattern('\bAAA\d{4}'),
            'card' => $this->pattern('\b5555\d{4}'),
            'last' => $this->pattern('(?<!\w)zz\d{3}'),
        ]);

        $this->assertSame('**redacted****redacted**', Scrubber::processMessage('55551234AAA1234'));
        $this->assertSame('**redacted****redacted****redacted**', Scrubber::processMessage('55551234AAA1234zz123'));
    }

    public function test_real_credentials_glued_together_are_all_redacted(): void
    {
        $key = (new OpenAiApiKey)->getTestableString();

        $this->assertSame('**redacted****redacted**', Scrubber::processMessage('5555555555554444'.$key));
    }

    /**
     * What a looser pattern finds inside a credential must not keep the right
     * pattern from finding all of it, in whichever order they come.
     */
    public function test_a_glued_credential_that_a_looser_pattern_partly_matches_is_redacted_whole(): void
    {
        $patterns = [
            'card' => $this->pattern('\b5555\d{4}'),
            'token' => $this->pattern('(?<!\w)tok_[a-z]{4}\d{6}[a-z]{4}'),
            'digits' => $this->pattern('\d{6}'),
        ];

        foreach ([$patterns, array_reverse($patterns)] as $collection) {
            $this->useCollection($collection);

            $this->assertSame('**redacted****redacted**', Scrubber::processMessage('55551234tok_abcd987654wxyz'));
        }
    }

    public function test_looking_again_beside_a_match_neither_counts_nor_redacts_it_twice(): void
    {
        $this->useCollection([
            'secret::x' => $this->secret('abc'),
            'stars' => $this->pattern('\*{2,}'),
            'broad' => $this->pattern('ab\w'),
        ]);

        $result = Scrubber::test('é abcdef é');

        $this->assertSame('é **redacted**def é', $result['scrubbed']);
        $this->assertSame(2, array_sum($result['patterns']), 'One hit for each of the two patterns that match abc.');
    }

    /**
     * The first match can take the start of the next credential and leave its
     * punctuation next to it.
     */
    public function test_a_match_that_runs_into_the_next_credential_does_not_expose_the_rest(): void
    {
        $this->assertSame(
            'req **redacted** done',
            Scrubber::processMessage('req 123e4567-e89b-12d3-a456-42661417400010.20.30.40 done')
        );
    }
}
