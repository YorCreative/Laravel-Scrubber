<?php

namespace YorCreative\Scrubber\Tests\Unit\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Events\SensitiveDataDetected;
use YorCreative\Scrubber\Interfaces\RegexCollectionInterface;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Services\ScrubberService;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('ScrubberService')]
#[Group('Unit')]
class PatternFailureTest extends TestCase
{
    private string $errorLog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->errorLog = tempnam(sys_get_temp_dir(), 'scrubber-error-log-');

        ScrubberService::resetPatternFailures();
    }

    protected function tearDown(): void
    {
        @unlink($this->errorLog);

        parent::tearDown();
    }

    /**
     * Load only the given patterns, and send error_log() to a file this test
     * can read. PHPUnit points error_log at its own capture once setUp() has
     * run and restores it afterwards, so the redirect happens in the test body.
     */
    private function useCollection(array $patterns): void
    {
        app()->instance(RegexRepository::class, new RegexRepository(collect($patterns)));
        ini_set('error_log', $this->errorLog);
    }

    private function pattern(string $pattern, bool $secret = false): RegexCollectionInterface
    {
        return new class($pattern, $secret) implements RegexCollectionInterface
        {
            public function __construct(private string $pattern, private bool $secret) {}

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
        };
    }

    /**
     * Run $callback with PCRE limits low enough to make any pattern fail. The
     * limits are lifted before returning: PHPUnit runs its own regexes over
     * the captured error log before tearDown().
     */
    private function withExhaustedBacktracking(callable $callback): mixed
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            return $callback();
        } finally {
            ini_restore('pcre.jit');
            ini_restore('pcre.backtrack_limit');
        }
    }

    private function errorLogLines(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents($this->errorLog))));
    }

    public function test_invalid_pattern_fails_closed(): void
    {
        $this->useCollection(['broken' => $this->pattern('(unclosed')]);

        $this->assertSame('**redacted**', Scrubber::processMessage('contains sk-private-8888'));
    }

    public function test_backtrack_limit_failure_fails_closed(): void
    {
        $this->useCollection(['catastrophic' => $this->pattern('(?:\D+|<\d+>)*[!?]')]);

        $scrubbed = $this->withExhaustedBacktracking(fn () => Scrubber::processMessage('foobar foobar foobar'));

        $this->assertSame('**redacted**', $scrubbed);
    }

    public function test_failure_in_one_array_value_does_not_leak_siblings(): void
    {
        $this->useCollection(['broken' => $this->pattern('(unclosed')]);

        $scrubbed = Scrubber::processMessage(['a' => 'x-value', 'b' => ['c' => 'y-value']]);

        // Every key and value fails closed, and the structure is kept.
        $this->assertSame(['**redacted**' => '**redacted**', '**redacted**#2' => ['**redacted**' => '**redacted**']], $scrubbed);
    }

    public function test_an_error_inside_the_scrubber_fails_an_array_closed_and_is_reported(): void
    {
        // A failure that is not a pattern's: the repository itself breaks.
        app()->instance(RegexRepository::class, new class(collect()) extends RegexRepository
        {
            public function getRegexCollection(): Collection
            {
                throw new \TypeError('boom');
            }
        });
        ini_set('error_log', $this->errorLog);

        $scrubbed = Scrubber::processMessage(['a' => 'x-value']);

        $this->assertSame(['**redacted**' => '**redacted**'], $scrubbed);
        $lines = $this->errorLogLines();
        $this->assertNotEmpty($lines, 'Nothing was reported for a failure inside the scrubber.');
        $this->assertStringContainsString('TypeError', $lines[0]);
        $this->assertStringNotContainsString('x-value', implode("\n", $lines));
    }

    public function test_scrubber_test_fails_closed(): void
    {
        $this->useCollection(['broken' => $this->pattern('(unclosed')]);

        $this->assertSame('**redacted**', Scrubber::test('contains sk-private-8888')['scrubbed']);
    }

    public function test_secret_values_are_matched_literally_without_pcre_backtracking(): void
    {
        $ciphertext = (new Secret('db.password', 'Hunter2-9999'))->getVariable();
        $this->useCollection(['secret::db.password' => $this->pattern($ciphertext, secret: true)]);

        $scrubbed = $this->withExhaustedBacktracking(fn () => Scrubber::processMessage('foobar foobar foobar Hunter2-9999'));

        $this->assertSame('foobar foobar foobar **redacted**', $scrubbed);
        $this->assertSame('', (string) file_get_contents($this->errorLog));
    }

    public function test_failure_is_reported_once_per_pattern(): void
    {
        $this->useCollection(['broken' => $this->pattern('(unclosed')]);

        Scrubber::processMessage('one');
        Scrubber::processMessage('two');
        Scrubber::processMessage('three');

        $lines = array_filter($this->errorLogLines(), fn ($line) => str_contains($line, '"broken"'));
        $this->assertCount(1, $lines, 'error_log: '.implode(' | ', $this->errorLogLines()));
    }

    public function test_failure_is_reported_again_after_an_hour(): void
    {
        $this->useCollection(['broken' => $this->pattern('(unclosed')]);

        Scrubber::processMessage('one');
        $this->travel(59)->minutes();
        Scrubber::processMessage('two');
        $this->travel(2)->minutes();
        Scrubber::processMessage('three');

        $lines = array_filter($this->errorLogLines(), fn ($line) => str_contains($line, '"broken"'));
        $this->assertCount(2, $lines, 'error_log: '.implode(' | ', $this->errorLogLines()));
    }

    public function test_a_failing_event_listener_is_not_a_pattern_failure(): void
    {
        config()->set('scrubber.events.enabled', true);
        Event::listen(SensitiveDataDetected::class, function () {
            throw new \RuntimeException('listener broke');
        });
        $this->useCollection(['private_key' => $this->pattern('sk-private-\d+')]);

        $this->assertSame('contains **redacted**', Scrubber::processMessage('contains sk-private-8888'));
        $this->assertSame([], $this->errorLogLines());
    }

    public function test_failure_inside_log_processor_does_not_recurse(): void
    {
        $handler = $this->scrubbedLogChannel();
        $this->useCollection(['broken' => $this->pattern('(unclosed')]);

        Log::info('hello sk-private-8888');

        $messages = array_map(fn ($record) => $record->message, $handler->getRecords());
        $this->assertSame(['**redacted**'], $messages);
        $this->assertCount(1, $this->errorLogLines(), 'error_log: '.implode(' | ', $this->errorLogLines()));
    }

    public function test_a_match_on_every_byte_is_redacted_without_holding_every_match_in_memory(): void
    {
        $this->useCollection(['one_char' => $this->pattern('x')]);
        $content = str_repeat('x', 65536);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $scrubbed = Scrubber::processMessage($content);
        $peak = memory_get_peak_usage() - $before;

        $this->assertLessThan(8 * 1024 * 1024, $peak, 'Peak memory while scrubbing: '.round($peak / 1048576, 1).' MiB');
        $this->assertSame(str_repeat('**redacted**', 65536), $scrubbed);
        $this->assertSame([], $this->errorLogLines());
    }

    public function test_every_match_is_counted_however_many_there_are(): void
    {
        $regex = $this->pattern('x');
        $this->useCollection(['one_char' => $regex]);
        Scrubber::resetStats();

        $this->assertSame(str_repeat('**redacted** ', 10001), Scrubber::processMessage(str_repeat('x ', 10001)));
        $this->assertSame(['total_scrubs' => 10001, 'patterns_matched' => [class_basename($regex) => 10001]], Scrubber::getStats());
    }

    public function test_a_value_held_by_many_secrets_is_one_hit(): void
    {
        $this->useCollection(array_map(fn (int $i) => $this->pattern((new Secret("s{$i}", $i % 2 ? 'Production' : 'production'))->getVariable(), secret: true), range(0, 19)));

        $result = Scrubber::test('in production');

        $this->assertSame('in **redacted**', $result['scrubbed']);
        $this->assertSame([1], array_values($result['patterns']));
    }

    public function test_empty_matches_are_not_matches(): void
    {
        $this->useCollection(['optional_digits' => $this->pattern('\d*')]);
        $content = str_repeat('x', 20000);

        $this->assertSame($content, Scrubber::processMessage($content));
        $this->assertSame([], $this->errorLogLines());
    }

    public function test_a_pattern_that_can_match_empty_still_redacts_its_real_matches(): void
    {
        $this->useCollection(['optional_digits' => $this->pattern('\d*')]);
        $padding = str_repeat('x', 20000);

        $this->assertSame($padding.'**redacted**', Scrubber::processMessage($padding.'123'));
    }

    public function test_large_captures_are_released_between_matches(): void
    {
        $this->useCollection(['lookahead' => $this->pattern('x(?=(.{20000}))')]);
        $content = str_repeat('x', 29000);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $scrubbed = Scrubber::processMessage($content);
        $peak = memory_get_peak_usage() - $before;

        $this->assertLessThan(16 * 1024 * 1024, $peak);
        $this->assertSame(str_repeat('**redacted**', 9000).str_repeat('x', 20000), $scrubbed);
    }

    private const LOGGED = 'value-sentinel-4e5f';

    private const CALLBACK_MESSAGE = 'callback-message-sentinel-6a7b';

    /**
     * A pattern whose replacement callback throws. The pattern itself is
     * fine, so only the replacement can fail the scan.
     */
    private function throwingReplacement(?\Throwable $failure = null): RegexCollectionInterface
    {
        return new class($failure ?? new \RuntimeException(self::CALLBACK_MESSAGE)) implements RegexCollectionInterface
        {
            public function __construct(private \Throwable $failure) {}

            public function isSecret(): bool
            {
                return false;
            }

            public function getPattern(): string
            {
                return 'value-sentinel-\w+';
            }

            public function getTestableString(): string
            {
                return '';
            }

            public function getReplacementValue(): ?string
            {
                throw $this->failure;
            }
        };
    }

    public function test_a_throwing_replacement_fails_a_string_closed(): void
    {
        config()->set('scrubber.redaction', '[[configured]]');
        $this->useCollection(['masked' => $this->throwingReplacement()]);

        $this->assertSame('[[configured]]', Scrubber::processMessage('contains '.self::LOGGED));
    }

    public function test_a_throwing_replacement_fails_only_its_array_leaf_closed(): void
    {
        config()->set('scrubber.redaction', '[[configured]]');
        $this->useCollection(['masked' => $this->throwingReplacement()]);

        $scrubbed = Scrubber::processMessage(['keep' => 'hello', 'leaf' => 'contains '.self::LOGGED]);

        $this->assertSame(['keep' => 'hello', 'leaf' => '[[configured]]'], $scrubbed);
    }

    public function test_a_throwing_replacement_fails_an_emitted_log_closed(): void
    {
        config()->set('scrubber.redaction', '[[configured]]');
        $handler = $this->scrubbedLogChannel();
        $this->useCollection(['masked' => $this->throwingReplacement()]);

        Log::info('contains '.self::LOGGED);

        $messages = array_map(fn ($record) => $record->message, $handler->getRecords());
        $this->assertSame(['[[configured]]'], $messages);
    }

    public function test_a_throwing_replacement_fails_scrubber_test_closed(): void
    {
        config()->set('scrubber.redaction', '[[configured]]');
        $this->useCollection(['masked' => $this->throwingReplacement()]);

        $result = Scrubber::test('contains '.self::LOGGED);

        $this->assertTrue($result['matched']);
        $this->assertSame('[[configured]]', $result['scrubbed']);

        // Scrubber::test() reports through its own path.
        $lines = $this->errorLogLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('"masked"', $lines[0]);
        $this->assertStringContainsString('RuntimeException', $lines[0]);
        $this->assertStringNotContainsString(self::LOGGED, $lines[0]);
        $this->assertStringNotContainsString(self::CALLBACK_MESSAGE, $lines[0]);
    }

    public function test_a_throwing_replacement_records_no_stats(): void
    {
        $this->useCollection(['masked' => $this->throwingReplacement()]);
        Scrubber::resetStats();

        Scrubber::processMessage('contains '.self::LOGGED);

        $this->assertSame(['total_scrubs' => 0, 'patterns_matched' => []], Scrubber::getStats());
    }

    public function test_a_throwing_replacement_is_reported_without_the_value_or_its_message(): void
    {
        $this->useCollection(['masked' => $this->throwingReplacement()]);

        Scrubber::processMessage('contains '.self::LOGGED);

        $lines = $this->errorLogLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('"masked"', $lines[0]);
        $this->assertStringContainsString('RuntimeException', $lines[0]);
        $this->assertStringNotContainsString(self::LOGGED, $lines[0]);
        $this->assertStringNotContainsString(self::CALLBACK_MESSAGE, $lines[0]);
    }

    public function test_an_anonymous_exception_class_is_reported_without_its_nul_byte_or_path(): void
    {
        $this->useCollection(['masked' => $this->throwingReplacement(new class(self::CALLBACK_MESSAGE) extends \RuntimeException {})]);

        Scrubber::processMessage('contains '.self::LOGGED);

        $log = (string) file_get_contents($this->errorLog);
        $this->assertStringContainsString('RuntimeException@anonymous', $log);
        $this->assertStringNotContainsString("\0", $log);
        $this->assertStringNotContainsString(__FILE__, $log);
    }

    public function test_a_failing_secret_is_reported_by_position_not_by_its_key(): void
    {
        $this->useCollection([
            'secret::app.ok' => $this->pattern((new Secret('app.ok', 'Hunter2-9999'))->getVariable(), secret: true),
            "secret::app.field-text-sentinel\n[fake] line" => $this->pattern('not-a-ciphertext', secret: true),
        ]);

        Scrubber::processMessage('anything');

        $log = (string) file_get_contents($this->errorLog);
        $this->assertStringContainsString('"secret #2"', $log);
        $this->assertStringNotContainsString('field-text-sentinel', $log);
        $this->assertStringNotContainsString('app.ok', $log);
        $this->assertCount(1, $this->errorLogLines());
    }

    public function test_a_failing_pattern_key_is_reported_without_control_characters(): void
    {
        $this->useCollection(["broken\e[2J\nname" => $this->pattern('(unclosed')]);

        Scrubber::processMessage('anything');

        $lines = $this->errorLogLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('"broken?[2J?name"', $lines[0]);
    }

    public function test_a_long_self_overlapping_literal_run_is_one_match(): void
    {
        $this->useCollection(['secret::token' => $this->pattern((new Secret('token', 'aaaa'))->getVariable(), secret: true)]);

        $this->assertSame('x**redacted**y', Scrubber::processMessage('x'.str_repeat('a', 50000).'y'));
        $this->assertSame([], $this->errorLogLines());
    }
}
