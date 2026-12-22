<?php

namespace YorCreative\Scrubber\Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Scrubbing removes sensitive text, not the data around it, however much of
 * either there is.
 */
#[Group('Feature')]
class LargeContentTest extends TestCase
{
    private const SECRET = 'sk_live_EXAMPLENOTAREAL01';

    public function test_a_document_with_many_matches_keeps_the_text_between_them(): void
    {
        $rows = 10001;
        $document = implode(',', array_map(fn (int $i) => "u{$i}@example.com", range(1, $rows)));

        $scrubbed = Scrubber::processMessage($document);

        $this->assertSame($rows - 1, substr_count($scrubbed, ','));
        $this->assertStringNotContainsString('example.com', $scrubbed);
    }

    public function test_an_exception_after_a_long_list_is_still_logged(): void
    {
        config()->set('scrubber.max_items', 100);

        $scrubbed = Scrubber::processMessage([
            'ids' => array_fill(0, 200, 1),
            'exception' => new \RuntimeException('outer '.self::SECRET, 0, new \LogicException('inner '.self::SECRET)),
            'late' => ['cut' => true],
        ]);

        $this->assertSame('[item limit reached]', $scrubbed['late'], 'The list must exhaust the budget for this test to mean anything.');
        $this->assertSame('outer **redacted**', $scrubbed['exception']['message']);
        $this->assertNotEmpty($scrubbed['exception']['trace']);
        $this->assertIsArray($scrubbed['exception']['trace']);
        $this->assertSame('inner **redacted**', $scrubbed['exception']['previous']['message']);
    }

    public function test_thousands_of_wide_rows_are_kept(): void
    {
        $rows = array_fill(0, 6000, ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5]);

        $this->assertSame(['rows' => $rows], Scrubber::processMessage(['rows' => $rows]));
    }

    public function test_the_item_limit_is_configurable(): void
    {
        $content = ['rows' => array_fill(0, 50, ['a' => 1]), 'last' => ['b' => 2]];

        config()->set('scrubber.max_items', 20);
        $this->assertSame('[item limit reached]', Scrubber::processMessage($content)['last']);

        config()->set('scrubber.max_items', 0);
        $this->assertSame($content, Scrubber::processMessage($content), '0 removes the limit.');

        // A config published before the option existed.
        config()->offsetUnset('scrubber.max_items');
        $this->assertSame($content, Scrubber::processMessage($content));
    }

    public function test_many_exceptions_sharing_children_stay_bounded(): void
    {
        config()->set('scrubber.max_items', 100);
        $node = ['leaf' => 1];
        for ($i = 0; $i < 40; $i++) {
            $node = ['e' => new \RuntimeException('x'), 'a' => $node, 'b' => $node];
        }

        $start = microtime(true);
        Scrubber::processMessage($node);

        $this->assertLessThan(5.0, microtime(true) - $start);
        app()->forgetInstance(RegexRepository::class);
    }

    /**
     * PCRE cannot compile a pattern this long. Every pattern that fails to
     * run redacts everything, so this one value would blank the whole log.
     */
    public function test_an_oversized_config_value_is_redacted_without_blanking_everything_else(): void
    {
        $value = 'Start.'.str_repeat('0123456789', 5000).'$end';
        config()->set('app.big_token', $value);
        config()->set('scrubber.config_loader', ['app.big_token']);
        app()->forgetInstance(RegexRepository::class);

        $this->assertSame(
            ['user' => 5, 'dump' => 'x **redacted** y'],
            Scrubber::processMessage(['user' => 5, 'dump' => 'x '.strtoupper($value).' y'])
        );
        $this->artisan('scrubber:validate')->assertExitCode(0);
    }

    public function test_entries_whose_keys_are_redacted_are_all_kept(): void
    {
        $this->assertSame(
            ['**redacted**' => 1, '**redacted**#2' => 2, 'plain' => 3, '**redacted**#3' => 4],
            Scrubber::processMessage(['ann@example.com' => 1, 'bob@example.com' => 2, 'plain' => 3, 'cy@example.com' => 4])
        );
    }

    public function test_the_items_exceptions_get_past_the_limit_are_bounded(): void
    {
        config()->set('scrubber.max_items', 100);
        $exception = new \RuntimeException('deep');
        for ($i = 0; $i < 60; $i++) {
            $exception = new \RuntimeException('e'.$i, 0, $exception);
        }

        $scrubbed = Scrubber::processMessage(['ids' => array_fill(0, 200, 1), 'errors' => null] + array_fill(0, 2000, $exception));

        $this->assertSame('e59', $scrubbed[0]['message']);
        $this->assertSame('[item limit reached]', $scrubbed[1999]);
    }

    public function test_a_chain_of_exceptions_is_charged_once_for_each_item(): void
    {
        config()->set('scrubber.max_items', 100);
        $chain = new \RuntimeException('deep');
        for ($i = 0; $i < 4; $i++) {
            $chain = new \RuntimeException('e'.$i, 0, $chain);
        }

        $scrubbed = Scrubber::processMessage(array_merge(array_fill(0, 200, 1), array_fill(0, 2000, $chain)));
        $kept = array_filter($scrubbed, 'is_array');

        $this->assertLessThan(2000, count($kept), 'The reserve must run out for this test to mean anything.');
        $this->assertEqualsWithDelta(25000, count($kept, COUNT_RECURSIVE) - count($kept), 1000);
    }
}
