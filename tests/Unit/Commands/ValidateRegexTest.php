<?php

namespace YorCreative\Scrubber\Tests\Unit\Commands;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Interfaces\RegexCollectionInterface;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('Commands')]
#[Group('Unit')]
class ValidateRegexTest extends TestCase
{
    public function test_validate_command_handles_pattern_containing_tilde()
    {
        $regexClass = new class implements RegexCollectionInterface
        {
            public function isSecret(): bool
            {
                return false;
            }

            public function getPattern(): string
            {
                return '~abc~';
            }

            public function getTestableString(): string
            {
                return 'token ~abc~ should match';
            }
        };

        $regexRepository = new RegexRepository(collect(['tilde_test' => $regexClass]));
        $this->app->instance(RegexRepository::class, $regexRepository);

        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('PASS')
            ->assertExitCode(0);
    }

    private function pattern(string $pattern, string $testable, bool $secret = false): RegexCollectionInterface
    {
        return new class($pattern, $testable, $secret) implements RegexCollectionInterface
        {
            public function __construct(private string $pattern, private string $testable, private bool $secret) {}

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
                return $this->testable;
            }
        };
    }

    public function test_a_secret_that_no_longer_decrypts_is_reported_and_the_rest_still_run()
    {
        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            'secret::stale' => $this->pattern('encrypted-with-an-old-app-key', 'unused', secret: true),
            'ok' => $this->pattern('abc', 'token abc'),
        ])));

        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('secret #1 | ERROR  | Pattern could not be checked (Illuminate\Contracts\Encryption\DecryptException)')
            ->expectsOutputToContain('1 passed, 1 failed')
            ->assertExitCode(1);
    }

    public function test_an_invalid_pattern_is_reported_as_an_error()
    {
        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            'broken' => $this->pattern('(unclosed', 'unclosed'),
        ])));

        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('ERROR')
            ->assertExitCode(1);
    }

    public function test_validate_command_passes_with_normal_patterns()
    {
        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('PASS')
            ->assertExitCode(0);
    }

    public function test_a_replacement_value_that_looks_like_a_backreference_is_flagged(): void
    {
        $partialMask = new class implements RegexCollectionInterface
        {
            public function isSecret(): bool
            {
                return false;
            }

            public function getPattern(): string
            {
                return '(\d{4})-\d{4}-\d{4}-(\d{4})';
            }

            public function getTestableString(): string
            {
                return '4242-4242-4242-4242';
            }

            public function getReplacementValue(): ?string
            {
                return '$1-****-****-$2';
            }
        };

        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            'partial_mask' => $partialMask,
            'ok' => $this->pattern('abc', 'token abc'),
        ])));

        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('partial_mask | WARN')
            ->expectsOutputToContain('inserted literally')
            ->expectsOutputToContain('2 passed, 0 failed')
            ->assertExitCode(0);
    }

    public function test_secret_validation_uses_literal_case_insensitive_matches(): void
    {
        $ciphertext = (new Secret('token', 't~k.en[123]'))->getVariable();
        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            'secret::present' => $this->pattern($ciphertext, 'T~K.EN[123] and t~k.en[123]', secret: true),
            'secret::missing' => $this->pattern($ciphertext, 't~kxen1', secret: true),
        ])));

        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('secret #1 | PASS')
            ->expectsOutputToContain('secret #2 | FAIL')
            ->expectsOutputToContain('1 passed, 1 failed')
            ->assertExitCode(1);
    }

    public function test_a_pattern_that_only_matches_empty_fails(): void
    {
        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            'empty_only' => $this->pattern('x*', 'abc'),
        ])));

        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('empty_only | FAIL')
            ->expectsOutputToContain('0 passed, 1 failed')
            ->assertExitCode(1);
    }

    public function test_a_pattern_that_can_match_empty_passes_on_a_genuine_match(): void
    {
        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            'optional' => $this->pattern('x*', 'abxxc'),
        ])));

        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('optional | PASS')
            ->expectsOutputToContain('1 passed, 0 failed')
            ->assertExitCode(0);
    }

    public function test_mixed_rows_are_all_reported_through_the_final_summary(): void
    {
        $ciphertext = (new Secret('token', 'Hunter2-9999'))->getVariable();
        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            'ok' => $this->pattern('abc', 'token abc'),
            'empty_only' => $this->pattern('x*', 'abc'),
            'broken' => $this->pattern('(unclosed', 'unclosed'),
            'throws' => $this->throwingTestable('custom-message-sentinel'),
            'secret::token' => $this->pattern($ciphertext, 'value Hunter2-9999', secret: true),
        ])));

        $this->assertSame(1, Artisan::call('scrubber:validate'));
        $output = Artisan::output();
        $this->assertRows([
            'ok' => 'PASS',
            'empty_only' => 'FAIL',
            'broken' => 'ERROR',
            'throws' => 'ERROR',
            'secret #1' => 'PASS',
        ], $output);
        $this->assertStringContainsString('2 passed, 3 failed, 5 total.', $output);
    }

    public function test_a_custom_exception_message_is_not_printed(): void
    {
        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            'throws' => $this->throwingTestable('custom-message-sentinel'),
        ])));

        $this->assertSame(1, Artisan::call('scrubber:validate'));
        $output = Artisan::output();
        $this->assertRows(['throws' => 'ERROR'], $output);
        $this->assertStringContainsString('RuntimeException', $output);
        $this->assertStringNotContainsString('custom-message-sentinel', $output);
    }

    public function test_a_secret_row_is_labelled_without_its_key(): void
    {
        $ciphertext = (new Secret('token', 'Hunter2-9999'))->getVariable();
        $this->app->instance(RegexRepository::class, new RegexRepository(collect([
            "secret::app.field-text-sentinel\e[2J" => $this->pattern($ciphertext, 'value Hunter2-9999', secret: true),
            "custom\e[2Jname" => $this->pattern('abc', 'token abc'),
        ])));

        $this->assertSame(0, Artisan::call('scrubber:validate'));
        $output = Artisan::output();
        $this->assertRows(['secret #1' => 'PASS', 'custom?[2Jname' => 'PASS'], $output);
        $this->assertStringNotContainsString('field-text-sentinel', $output);
        $this->assertStringNotContainsString("\e", $output);
    }

    /**
     * @param  array<string, string>  $rows  label => status
     */
    private function assertRows(array $rows, string $output): void
    {
        foreach ($rows as $label => $status) {
            $this->assertMatchesRegularExpression('/\| '.preg_quote($label, '/').' +\| '.$status.' +\|/', $output);
        }
    }

    private function throwingTestable(string $message): RegexCollectionInterface
    {
        return new class($message) implements RegexCollectionInterface
        {
            public function __construct(private string $message) {}

            public function isSecret(): bool
            {
                return false;
            }

            public function getPattern(): string
            {
                return 'abc';
            }

            public function getTestableString(): string
            {
                throw new \RuntimeException($this->message);
            }
        };
    }
}
