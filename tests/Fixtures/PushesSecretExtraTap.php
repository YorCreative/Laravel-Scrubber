<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Handler\ProcessableHandlerInterface;

/**
 * A logging tap that registers a handler-level processor. Listed ahead of
 * ScrubberTap, its processor is on the handler before the scrubber's is.
 */
class PushesSecretExtraTap
{
    public function __invoke($logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            if ($handler instanceof ProcessableHandlerInterface) {
                $handler->pushProcessor(new SecretExtraProcessor);
            }
        }
    }
}
