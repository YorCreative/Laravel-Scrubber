<?php

namespace YorCreative\Scrubber\Support;

/**
 * Collects the spans to redact in one value, then replaces them in one pass.
 *
 * Coverage is kept as one byte per byte of content instead of a list of
 * spans, so memory depends on the content's length and not on how many
 * matches it holds: a broad pattern over a large value costs no more than one
 * match does.
 *
 * Spans that overlap, directly or through others, are one run and are
 * replaced once. Spans that only touch keep a replacement each.
 *
 * @internal
 */
final class RedactionMask
{
    private const NONE = "\0";

    /** The first byte of a run. */
    private const START = "\1";

    /** Any later byte of a run. */
    private const INSIDE = "\2";

    /** Spans starting on this byte want different replacements. */
    private const MIXED = "\xFF";

    private string $cover = '';

    /**
     * At each byte a span starts on, which replacement it wants: an index
     * into $replacements, as a byte.
     */
    private string $wanted = '';

    /**
     * @var array<int, string> from 1; replacements past the 254th are MIXED
     */
    private array $replacements = [];

    /**
     * @param  string  $default  replaces a run whose spans want different
     *                           replacements
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $content,
        private readonly string $default
    ) {}

    public function add(int $offset, int $length, string $replacement): void
    {
        if ($this->cover === '') {
            $this->cover = str_repeat(self::NONE, strlen($this->content));
            $this->wanted = $this->cover;
        }

        // A span starting inside a run joins it. One that another run starts
        // inside of absorbs that run's start.
        if ($this->cover[$offset] === self::NONE) {
            $this->cover[$offset] = self::START;
        }

        for ($i = $offset + 1, $end = $offset + $length; $i < $end; $i++) {
            $this->cover[$i] = self::INSIDE;
        }

        $index = $this->indexOf($replacement);

        $this->wanted[$offset] = match ($this->wanted[$offset]) {
            self::NONE, $index => $index,
            default => self::MIXED,
        };
    }

    public function render(): string
    {
        if ($this->cover === '') {
            return $this->content;
        }

        $result = '';
        $position = 0;
        $length = strlen($this->content);

        while (($start = $position + strcspn($this->cover, self::START, $position)) < $length) {
            $end = $start + 1 + strspn($this->cover, self::INSIDE, $start + 1);
            $result .= substr($this->content, $position, $start - $position);
            $result .= $this->replacementFor($start, $end);
            $position = $end;
        }

        return $result.substr($this->content, $position);
    }

    /**
     * Whether a span adds nothing to what is already covered.
     */
    public function covers(int $offset, int $length): bool
    {
        return $this->cover !== '' && strcspn($this->cover, self::NONE, $offset, $length) === $length;
    }

    /**
     * The content with every covered byte replaced by an asterisk, so offsets
     * stay the same.
     */
    public function blanked(): string
    {
        $result = $this->content;

        foreach ($this->coveredRanges() as [$start, $end]) {
            self::blank($result, $start, $end - $start);
        }

        return $result;
    }

    public static function blank(#[\SensitiveParameter] string &$text, int $offset, int $length): void
    {
        for ($i = $offset, $end = $offset + $length; $i < $end; $i++) {
            $text[$i] = '*';
        }
    }

    /**
     * Each stretch of covered bytes, as [start, end), runs that touch joined.
     *
     * @return \Generator<int, array{0: int, 1: int}>
     */
    private function coveredRanges(): \Generator
    {
        $length = strlen($this->cover);

        for ($end = 0; ($start = $end + strcspn($this->cover, self::START.self::INSIDE, $end)) < $length;) {
            $end = $start + strspn($this->cover, self::START.self::INSIDE, $start);

            yield [$start, $end];
        }
    }

    private function indexOf(string $replacement): string
    {
        $index = array_search($replacement, $this->replacements, true);

        if ($index === false) {
            $index = count($this->replacements) + 1;

            if ($index >= ord(self::MIXED)) {
                return self::MIXED;
            }

            $this->replacements[$index] = $replacement;
        }

        return chr($index);
    }

    private function replacementFor(int $start, int $end): string
    {
        // The distinct bytes in the run, less the "no span starts here" one.
        $wanted = ltrim(count_chars(substr($this->wanted, $start, $end - $start), 3), self::NONE);

        return strlen($wanted) === 1 && $wanted !== self::MIXED
            ? $this->replacements[ord($wanted)]
            : $this->default;
    }
}
