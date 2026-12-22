<?php

namespace YorCreative\Scrubber\Tests\Unit\Strategies\ContentProcessingStrategy;

use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Support\LogRecordFactory;
use YorCreative\Scrubber\Tests\Fixtures\ThrowingSerializer;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * The structured traversal must always return: a cyclic structure or an
 * object whose own serialization code throws replaces only its own branch
 * with a marker, and everything around it is still scrubbed and kept.
 */
#[Group('ContentProcessingStrategy')]
#[Group('Unit')]
class TraversalBoundsTest extends TestCase
{
    private const SECRET = 'sk_live_EXAMPLENOTAREAL01';

    private const DEPTH_MARKER = '[depth limit reached]';

    private const RECURSION_MARKER = '[recursion]';

    public function test_a_self_referencing_array_is_cut_at_the_cycle(): void
    {
        $content = ['count' => 3, 'flag' => true, 'token' => self::SECRET];
        $content['self'] = &$content;

        $scrubbed = Scrubber::processMessage($content);

        $this->assertSame(3, $scrubbed['count']);
        $this->assertTrue($scrubbed['flag']);
        $this->assertSame('**redacted**', $scrubbed['token']);
        $this->assertSame(self::RECURSION_MARKER, $scrubbed['self']['self']);
        $this->assertSame(3, $scrubbed['self']['count']);
    }

    public function test_an_array_that_references_itself_twice_per_level_returns(): void
    {
        // Two cycles per level: a depth limit alone would walk 2^limit branches.
        $content = ['keep' => 'value'];
        $content['left'] = &$content;
        $content['right'] = &$content;

        $scrubbed = Scrubber::processMessage($content);

        $this->assertSame('value', $scrubbed['keep']);
        $this->assertSame(self::RECURSION_MARKER, $scrubbed['left']['left']);
        $this->assertSame(self::RECURSION_MARKER, $scrubbed['left']['right']);
    }

    public function test_mutually_referencing_arrays_are_cut_at_the_cycle(): void
    {
        $a = ['name' => 'a'];
        $b = ['name' => 'b'];
        $a['b'] = &$b;
        $b['a'] = &$a;

        $scrubbed = Scrubber::processMessage(['root' => &$a]);

        // 'root' and $b['a'] are the same reference, so the cycle closes there.
        $this->assertSame('a', $scrubbed['root']['name']);
        $this->assertSame('b', $scrubbed['root']['b']['name']);
        $this->assertSame(self::RECURSION_MARKER, $scrubbed['root']['b']['a']);
    }

    public function test_a_shared_reference_that_is_not_a_cycle_is_walked_twice(): void
    {
        $shared = ['token' => self::SECRET];
        $content = ['first' => &$shared, 'second' => &$shared];

        $scrubbed = Scrubber::processMessage($content);

        $this->assertSame(['token' => '**redacted**'], $scrubbed['first']);
        $this->assertSame(['token' => '**redacted**'], $scrubbed['second']);
    }

    public function test_an_object_cycle_is_cut_at_the_cycle(): void
    {
        $node = new \stdClass;
        $node->name = 'node';
        $node->self = $node;
        $node->again = $node;

        $scrubbed = Scrubber::processMessage(['node' => $node]);

        $this->assertSame('node', $scrubbed['node']['name']);
        $this->assertSame(self::RECURSION_MARKER, $scrubbed['node']['self']);
        $this->assertSame(self::RECURSION_MARKER, $scrubbed['node']['again']);
    }

    public function test_a_json_serializer_returning_itself_is_cut_at_the_cycle(): void
    {
        $scrubbed = Scrubber::processMessage(['loop' => new class implements \JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                return ['me' => $this];
            }
        }]);

        $this->assertSame(['me' => self::RECURSION_MARKER], $scrubbed['loop']);
    }

    public function test_a_throwing_json_serializer_is_replaced_and_its_siblings_kept(): void
    {
        $scrubbed = Scrubber::processMessage([
            'before' => 1,
            'broken' => new ThrowingSerializer,
            'after' => self::SECRET,
            'nested' => ['broken' => new ThrowingSerializer, 'ok' => 2.5],
        ]);

        $this->assertSame(1, $scrubbed['before']);
        $this->assertSame('[unserializable '.ThrowingSerializer::class.']', $scrubbed['broken']);
        $this->assertSame('**redacted**', $scrubbed['after']);
        $this->assertSame('[unserializable '.ThrowingSerializer::class.']', $scrubbed['nested']['broken']);
        $this->assertSame(2.5, $scrubbed['nested']['ok']);
        $this->assertStringNotContainsString('serializer-failure-detail', var_export($scrubbed, true));
    }

    public function test_a_throwing_to_string_is_replaced(): void
    {
        $scrubbed = Scrubber::processMessage(['broken' => new class
        {
            public function __toString(): string
            {
                throw new \RuntimeException('serializer-failure-detail');
            }
        }]);

        $this->assertSame('[unserializable class@anonymous]', $scrubbed['broken']);
    }

    public function test_a_throwing_serializer_in_a_log_record_does_not_escape(): void
    {
        $record = LogRecordFactory::buildRecord(
            new \DateTimeImmutable('2022-08-15T22:12:32+00:00'),
            'testing',
            Level::Info->value,
            'message',
            ['broken' => new ThrowingSerializer, 'kept' => 'value'],
            ['broken' => new ThrowingSerializer, 'kept' => 'value']
        );

        $scrubbed = Scrubber::processMessage($record);

        $this->assertInstanceOf(LogRecord::class, $scrubbed);
        $this->assertSame('value', $scrubbed->context['kept']);
        $this->assertSame('value', $scrubbed->extra['kept']);
        $this->assertSame('[unserializable '.ThrowingSerializer::class.']', $scrubbed->context['broken']);
        $this->assertSame('[unserializable '.ThrowingSerializer::class.']', $scrubbed->extra['broken']);
    }

    public function test_sixty_four_levels_pass_through_unchanged(): void
    {
        $content = $this->nest(64, ['leaf' => 7]);

        $this->assertSame($content, Scrubber::processMessage($content));
    }

    public function test_a_branch_deeper_than_the_limit_is_replaced_and_siblings_kept(): void
    {
        $content = $this->nest(64, ['too_deep' => ['leaf' => 1], 'leaf' => 7, 'token' => self::SECRET]);

        $scrubbed = Scrubber::processMessage($content);

        $innermost = $scrubbed;
        for ($i = 1; $i < 64; $i++) {
            $innermost = $innermost['n'];
        }

        $this->assertSame(self::DEPTH_MARKER, $innermost['too_deep']);
        $this->assertSame(7, $innermost['leaf']);
        $this->assertSame('**redacted**', $innermost['token']);
    }

    public function test_a_very_deep_array_is_cut_at_the_limit(): void
    {
        $scrubbed = Scrubber::processMessage($this->nest(20000, ['leaf' => 1]));

        $innermost = $scrubbed;
        for ($i = 1; $i < 64; $i++) {
            $innermost = $innermost['n'];
        }

        $this->assertSame(['n' => self::DEPTH_MARKER], $innermost);
    }

    public function test_containers_past_the_item_budget_are_replaced_and_scalars_kept(): void
    {
        // 'blocks' itself, 247 blocks and their 24,700 entries: 24,948 items,
        // leaving 52 of 25,000. Block keys 0..99 repeat, so after the first
        // block every key is a remembered clean string and the walk is cheap.
        // The budget runs out partway through 'tail', which is kept whole.
        config()->set('scrubber.max_items', 25000);
        $blocks = array_fill(0, 247, array_fill(0, 100, 1));
        $tail = array_fill(0, 60, 'x');
        $content = [
            'blocks' => $blocks,
            'tail' => $tail,
            'late_array' => ['token' => self::SECRET],
            'late_object' => new \stdClass,
            'late_int' => 5,
            'late_secret' => self::SECRET,
        ];

        $scrubbed = Scrubber::processMessage($content);

        $this->assertSame($blocks, $scrubbed['blocks']);
        $this->assertSame($tail, $scrubbed['tail'], 'Scalars past the budget are kept.');
        $this->assertSame('[item limit reached]', $scrubbed['late_array']);
        $this->assertSame('[item limit reached]', $scrubbed['late_object']);
        $this->assertSame(5, $scrubbed['late_int']);
        $this->assertSame('**redacted**', $scrubbed['late_secret']);
    }

    public function test_the_item_budget_is_per_call(): void
    {
        config()->set('scrubber.max_items', 25000);
        // 20,201 items per call: two calls together would exceed the budget.
        $content = ['blocks' => array_fill(0, 200, array_fill(0, 100, 1)), 'nested' => ['kept' => true]];

        Scrubber::processMessage($content);
        $scrubbed = Scrubber::processMessage($content);

        $this->assertSame(['kept' => true], $scrubbed['nested']);
    }

    public function test_a_repeated_secret_is_redacted_and_counted_every_time(): void
    {
        Scrubber::resetStats();

        $scrubbed = Scrubber::processMessage([
            'clean' => 'same clean text',
            'again' => 'same clean text',
            'first' => self::SECRET,
            'second' => self::SECRET,
        ]);

        $this->assertSame('same clean text', $scrubbed['again']);
        $this->assertSame('**redacted**', $scrubbed['first']);
        $this->assertSame('**redacted**', $scrubbed['second']);
        $this->assertSame(2, Scrubber::getStats()['total_scrubs']);
    }

    /**
     * $levels nested arrays in total, counting the outermost: each wraps the
     * next under the key "n", and the innermost is $innermost.
     */
    private function nest(int $levels, array $innermost): array
    {
        $content = $innermost;

        for ($i = 1; $i < $levels; $i++) {
            $content = ['n' => $content];
        }

        return $content;
    }
}
