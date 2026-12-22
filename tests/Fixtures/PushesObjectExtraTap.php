<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Handler\ProcessableHandlerInterface;

/**
 * A logging tap that registers a handler-level processor adding objects to
 * extra (see ObjectExtraProcessor), so the scrubber meets them after it.
 */
class PushesObjectExtraTap
{
    public function __invoke($logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            if ($handler instanceof ProcessableHandlerInterface) {
                $handler->pushProcessor(new ObjectExtraProcessor);
            }
        }
    }
}
