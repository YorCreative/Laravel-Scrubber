<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use JsonSerializable;

/**
 * An object whose own JSON serializer fails, as a buggy DTO's might.
 */
class ThrowingSerializer implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        throw new \LogicException('serializer-failure-detail');
    }
}
