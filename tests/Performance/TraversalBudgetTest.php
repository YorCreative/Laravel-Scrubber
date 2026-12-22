<?php

namespace YorCreative\Scrubber\Tests\Performance;

use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * An object graph that shares children is walked once per path through it,
 * so a small graph can stand for an exponential amount of work. A budget of
 * visited items per call bounds it; ordinary large context stays whole.
 */
class TraversalBudgetTest extends TestCase
{
    private const LIMIT_MARKER = '[item limit reached]';

    protected function setUp(): void
    {
        parent::setUp();

        // Build the pattern repository outside the timed sections.
        Scrubber::processMessage(['warm' => 'up']);
    }

    public function test_a_binary_dag_of_depth_thirty_is_cut_short_quickly(): void
    {
        $node = new \stdClass;
        $node->leaf = 'value';

        for ($i = 0; $i < 30; $i++) {
            $parent = new \stdClass;
            $parent->a = $node;
            $parent->b = $node;
            $node = $parent;
        }

        $start = microtime(true);
        $scrubbed = Scrubber::processMessage(['dag' => $node, 'after' => 42]);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(2.0, $elapsed, "The DAG took {$elapsed}s.");
        $this->assertSame(42, $scrubbed['after'], 'A scalar after the cut keeps its value and type.');
        $this->assertStringContainsString(self::LIMIT_MARKER, json_encode($scrubbed));
        $this->assertIsArray($scrubbed['dag']['a'], 'Branches walked before the budget ran out are kept.');
    }

    public function test_nine_objects_that_all_list_each_other_are_cut_short_quickly(): void
    {
        $peers = [];
        for ($i = 0; $i < 9; $i++) {
            $peers[$i] = new \stdClass;
            $peers[$i]->id = $i;
        }
        foreach ($peers as $peer) {
            $peer->peers = $peers;
        }

        $start = microtime(true);
        $scrubbed = Scrubber::processMessage(['peers' => $peers]);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(2.0, $elapsed, "The peer graph took {$elapsed}s.");
        $this->assertSame(0, $scrubbed['peers'][0]['id']);
        $this->assertStringContainsString(self::LIMIT_MARKER, json_encode($scrubbed));
    }

    public function test_a_large_flat_list_of_scalars_is_unchanged(): void
    {
        config()->set('scrubber.max_items', 25000);
        // 25,001 entries is the shortest list that runs past a 25,000-item
        // limit on its own (with 'list' itself, its last two entries come
        // after it), so it is the cheapest proof that a long list of scalars
        // is never cut. Each distinct integer key still costs a full scan.
        $list = [];
        for ($i = 0; $i < 25001; $i++) {
            $list[] = $i % 2 === 0 ? 7 : 'item '.($i % 100);
        }

        $this->assertSame(['list' => $list], Scrubber::processMessage(['list' => $list]));
    }

    public function test_thousands_of_rows_are_unchanged(): void
    {
        $rows = [];
        for ($i = 0; $i < 4000; $i++) {
            $rows[] = ['id' => $i, 'status' => 'active', 'verified' => true, 'score' => 1.5];
        }

        $this->assertSame(['rows' => $rows], Scrubber::processMessage(['rows' => $rows]));
    }

    public function test_tens_of_thousands_of_redacted_keys_are_numbered_in_linear_time(): void
    {
        // One cheap pattern, so numbering, not scanning, decides the cost.
        // Time is compared across sizes, not against a clock: four times the
        // keys takes about four times as long when numbering is linear, and
        // about sixteen times when each key searches from #2 again.
        config()->set('scrubber.regex_loader', ['EmailAddress']);
        $this->app->forgetScopedInstances();
        Scrubber::processMessage(['warm' => 'up']);

        $small = $this->fastestNumbering(10000);
        $large = $this->fastestNumbering(40000);

        $this->assertLessThan(8.0, $large / $small, "10,000 keys took {$small}s and 40,000 took {$large}s.");
    }

    /**
     * The fastest of three runs that redact $count keys to the same marker.
     */
    private function fastestNumbering(int $count): float
    {
        $content = [];
        for ($i = 0; $i < $count; $i++) {
            $content["u{$i}@example.com"] = 1;
        }

        $fastest = INF;
        for ($run = 0; $run < 3; $run++) {
            $start = hrtime(true);
            $scrubbed = Scrubber::processMessage($content);
            $fastest = min($fastest, (hrtime(true) - $start) / 1e9);

            $this->assertCount($count, $scrubbed);
            $this->assertArrayHasKey("**redacted**#{$count}", $scrubbed);
        }

        return $fastest;
    }
}
