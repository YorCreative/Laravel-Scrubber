<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\TestHandler;

/**
 * A processor stack that never reports itself empty: popProcessor() keeps
 * returning processors instead of throwing a LogicException.
 */
class EndlessProcessorStackHandler extends TestHandler
{
    public int $pops = 0;

    public function popProcessor(): callable
    {
        // Stop a missing iteration cap with a failure rather than a hang.
        if (++$this->pops > 10000) {
            throw new \RuntimeException('popProcessor() was called 10000 times');
        }

        return fn ($record) => $record;
    }

    public function pushProcessor(callable $callback): HandlerInterface
    {
        return $this;
    }
}
