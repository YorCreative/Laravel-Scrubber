<?php

namespace YorCreative\Scrubber\Tests\Performance;

use YorCreative\Scrubber\Interfaces\RegexCollectionInterface;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Tests\TestCase;

class ScrubberPerformanceTest extends TestCase
{
    /**
     * Test that scrubbing 1000 simple messages completes in reasonable time.
     */
    public function test_string_scrubbing_performance(): void
    {
        $sensitiveData = 'Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U';

        $start = microtime(true);

        for ($i = 0; $i < 1000; $i++) {
            Scrubber::processMessage($sensitiveData);
        }

        $elapsed = microtime(true) - $start;

        $this->assertLessThan(
            5.0,
            $elapsed,
            "1000 string scrubs took {$elapsed}s, expected < 5s"
        );
    }

    /**
     * Test that scrubbing 1000 array messages completes in reasonable time.
     */
    public function test_array_scrubbing_performance(): void
    {
        $sensitiveData = [
            'user' => 'john@example.com',
            'token' => 'Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U',
            'api_key' => 'sk-1234567890abcdef',
        ];

        $start = microtime(true);

        for ($i = 0; $i < 1000; $i++) {
            Scrubber::processMessage($sensitiveData);
        }

        $elapsed = microtime(true) - $start;

        $this->assertLessThan(
            10.0,
            $elapsed,
            "1000 array scrubs took {$elapsed}s, expected < 10s"
        );
    }

    /**
     * Test that scrubbing nested arrays performs acceptably.
     */
    public function test_nested_array_scrubbing_performance(): void
    {
        $sensitiveData = [
            'level1' => [
                'level2' => [
                    'level3' => [
                        'secret' => 'ghp_1234567890abcdefghijklmnopqrstuvwxyz',
                    ],
                ],
            ],
            'another' => [
                'email' => 'test@example.com',
            ],
        ];

        $start = microtime(true);

        for ($i = 0; $i < 500; $i++) {
            Scrubber::processMessage($sensitiveData);
        }

        $elapsed = microtime(true) - $start;

        $this->assertLessThan(
            10.0,
            $elapsed,
            "500 nested array scrubs took {$elapsed}s, expected < 10s"
        );
    }

    /**
     * Test that scrubbing LogRecords performs acceptably.
     */
    public function test_log_record_scrubbing_performance(): void
    {
        $datetime = new \DateTimeImmutable;
        $message = 'User login with token: Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U';
        $context = ['ip' => '192.168.1.1'];

        $start = microtime(true);

        for ($i = 0; $i < 500; $i++) {
            $logRecord = $this->getTestLogRecord($datetime, $message, $context);
            Scrubber::processMessage($logRecord);
        }

        $elapsed = microtime(true) - $start;

        $this->assertLessThan(
            10.0,
            $elapsed,
            "500 log record scrubs took {$elapsed}s, expected < 10s"
        );
    }

    /**
     * A literal that overlaps itself is searched from one byte past each
     * occurrence. A long, highly periodic secret inside a long run of the
     * same text must still be scanned in time linear in the value.
     */
    public function test_periodic_literal_secret_scanning_performance(): void
    {
        foreach ([str_repeat('a', 4), str_repeat('a', 1000), str_repeat('ab', 500)] as $secret) {
            $this->useSecret($secret);
            $content = 'x'.str_repeat($secret, intdiv(1 << 20, strlen($secret))).'y';

            $start = microtime(true);
            $scrubbed = Scrubber::processMessage($content);
            $elapsed = microtime(true) - $start;

            $this->assertSame('x**redacted**y', $scrubbed);
            $this->assertLessThan(1.5, $elapsed, 'Scanning 1 MiB for a '.strlen($secret)."-byte periodic secret took {$elapsed}s, expected < 1.5s");
        }
    }

    /**
     * After a match, the search for the next one must not compare the whole
     * secret at every byte: a long secret that nearly matches everywhere --
     * all "a" but its last byte -- followed by a long run of "a".
     */
    public function test_long_near_miss_literal_secret_scanning_performance(): void
    {
        $secret = str_repeat('a', 9999).'b';
        $this->useSecret($secret);
        $content = $secret.str_repeat('a', 1 << 20);

        $start = microtime(true);
        $scrubbed = Scrubber::processMessage($content);
        $elapsed = microtime(true) - $start;

        $this->assertSame('**redacted**'.str_repeat('a', 1 << 20), $scrubbed);
        $this->assertLessThan(0.5, $elapsed, "Scanning 1 MiB after a 10,000-byte near-miss secret took {$elapsed}s, expected < 0.5s");
    }

    private function useSecret(string $secret): void
    {
        app()->instance(RegexRepository::class, new RegexRepository(collect([
            'secret::literal' => new class((new Secret('literal', $secret))->getVariable()) implements RegexCollectionInterface
            {
                public function __construct(private string $pattern) {}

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
                    return '';
                }
            },
        ])));
    }

    /**
     * An exception expands into dozens of strings, and every secret is
     * matched against each. Decrypting them all again for every string made
     * that the dominant cost of logging an error.
     */
    public function test_an_exception_is_logged_quickly_with_hundreds_of_secrets(): void
    {
        $patterns = [];
        for ($i = 0; $i < 300; $i++) {
            $patterns["secret::{$i}"] = new class((new Secret('s', "secret-value-{$i}"))->getVariable()) implements RegexCollectionInterface
            {
                public function __construct(private string $pattern) {}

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
                    return '';
                }
            };
        }
        app()->instance(RegexRepository::class, new RegexRepository(collect($patterns)));
        $context = ['trace' => array_map(fn (int $i) => "/app/file{$i}.php:{$i}", range(1, 100))];
        Scrubber::processMessage($context);

        $start = microtime(true);
        Scrubber::processMessage($context);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(0.1, $elapsed, "Took {$elapsed}s.");
    }
}
