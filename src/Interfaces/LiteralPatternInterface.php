<?php

namespace YorCreative\Scrubber\Interfaces;

/**
 * A pattern that matches one fixed text. It is searched for as text rather
 * than compiled, which PCRE refuses beyond a length a long value can reach.
 *
 * @internal
 */
interface LiteralPatternInterface extends RegexCollectionInterface
{
    public function getLiteral(): string;
}
