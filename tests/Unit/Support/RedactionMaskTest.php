<?php

namespace YorCreative\Scrubber\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use YorCreative\Scrubber\Support\RedactionMask;

#[Group('Unit')]
class RedactionMaskTest extends TestCase
{
    public function test_nothing_marked_leaves_the_content_alone(): void
    {
        $this->assertSame('abc', (new RedactionMask('abc', '*'))->render());
        $this->assertSame('', (new RedactionMask('', '*'))->render());
    }

    public function test_adjacent_spans_keep_their_own_replacements(): void
    {
        $mask = new RedactionMask('aabbcc', '*');
        $mask->add(2, 2, 'B');
        $mask->add(0, 2, 'A');

        $this->assertSame('ABcc', $mask->render());
    }

    public function test_overlapping_spans_with_different_replacements_get_the_default(): void
    {
        $mask = new RedactionMask('xabcdy', '*');
        $mask->add(1, 3, 'A');
        $mask->add(3, 2, 'B');

        $this->assertSame('x*y', $mask->render());
    }

    /**
     * Compared with sorting and merging the spans, for random spans added in
     * random order: overlapping spans are one run, touching ones are not.
     */
    public function test_it_agrees_with_sorting_and_merging_the_spans(): void
    {
        mt_srand(20261221);

        for ($round = 0; $round < 3000; $round++) {
            $length = mt_rand(1, 24);
            $content = substr(str_repeat('abcdefghijklmnopqrstuvwxyz', 1), 0, $length);
            $spans = [];

            for ($i = mt_rand(0, 8); $i > 0; $i--) {
                $offset = mt_rand(0, $length - 1);
                $spans[] = [$offset, mt_rand(1, $length - $offset), ['A', 'B', '*'][mt_rand(0, 2)]];
            }

            $mask = new RedactionMask($content, '*');
            foreach ($spans as $span) {
                $mask->add(...$span);
            }

            $this->assertSame(self::sortedAndMerged($content, $spans), $mask->render(), json_encode([$content, $spans]));
        }
    }

    /**
     * More distinct replacements than a byte can number: a run must never get
     * another span's replacement.
     */
    public function test_hundreds_of_distinct_replacements_never_borrow_one_another(): void
    {
        $mask = new RedactionMask(str_repeat('x', 600), '*');
        for ($i = 0; $i < 600; $i++) {
            $mask->add($i, 1, "<{$i}>");
        }

        $rendered = $mask->render();

        $this->assertStringStartsWith('<0><1><2>', $rendered);
        $this->assertStringNotContainsString('x', $rendered);
        foreach (array_count_values(preg_split('/(?<=>)|(?<=\*)/', $rendered, -1, PREG_SPLIT_NO_EMPTY)) as $marker => $times) {
            $this->assertTrue($marker === '*' || $times === 1, "{$marker} appears {$times} times");
        }
    }

    private static function sortedAndMerged(string $content, array $spans): string
    {
        usort($spans, fn ($a, $b) => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);
        $runs = [];

        foreach ($spans as [$offset, $length, $replacement]) {
            $last = array_key_last($runs);

            if ($last !== null && $offset < $runs[$last][1]) {
                $runs[$last][1] = max($runs[$last][1], $offset + $length);
                $runs[$last][2] = $runs[$last][2] === $replacement ? $replacement : '*';

                continue;
            }

            $runs[] = [$offset, $offset + $length, $replacement];
        }

        $result = '';
        $position = 0;

        foreach ($runs as [$start, $end, $replacement]) {
            $result .= substr($content, $position, $start - $position).$replacement;
            $position = $end;
        }

        return $result.substr($content, $position);
    }
}
