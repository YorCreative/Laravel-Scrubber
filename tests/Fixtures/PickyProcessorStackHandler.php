<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\TestHandler;

/**
 * A processor stack that takes the scrubber but will not take back some of
 * its own processors, and can be made to fail part way through emptying.
 */
class PickyProcessorStackHandler extends TestHandler
{
    private int $pops = 0;

    /**
     * @param  callable[]  $processors  in the order they run
     * @param  callable[]  $refuse  processors pushProcessor() refuses
     * @param  int|null  $popFailsAt  the pop that throws a RuntimeException
     */
    public function __construct(array $processors, private array $refuse = [], private ?int $popFailsAt = null)
    {
        parent::__construct();

        $this->processors = array_values($processors);
    }

    public function popProcessor(): callable
    {
        if ($this->popFailsAt !== null && ++$this->pops >= $this->popFailsAt) {
            throw new \RuntimeException('This stack cannot be emptied.');
        }

        return parent::popProcessor();
    }

    public function pushProcessor(callable $callback): HandlerInterface
    {
        if (\in_array($callback, $this->refuse, true)) {
            throw new \LogicException('This handler will not take that processor.');
        }

        return parent::pushProcessor($callback);
    }
}
