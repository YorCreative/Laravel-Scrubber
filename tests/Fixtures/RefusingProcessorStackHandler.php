<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;

/**
 * A processor stack fixed when the handler is built: popProcessor() works,
 * pushProcessor() refuses every callable -- the scrubber's, and the handler's
 * own processors put back after it.
 */
class RefusingProcessorStackHandler extends TestHandler
{
    public int $closed = 0;

    public int $resets = 0;

    /**
     * @param  callable[]  $processors  in the order they run
     */
    public function __construct(array $processors = [], bool $bubble = true, Level $level = Level::Debug)
    {
        parent::__construct($level, $bubble);

        $this->processors = array_values($processors);
    }

    public function pushProcessor(callable $callback): HandlerInterface
    {
        throw new \LogicException('This handler takes no processors after it is built.');
    }

    public function close(): void
    {
        $this->closed++;

        parent::close();
    }

    public function reset(): void
    {
        $this->resets++;

        parent::reset();
    }
}
