<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Handler\AbstractHandler;
use Monolog\LogRecord;

/**
 * A handler whose transport is down: every record it is given throws, the
 * way a fallback group's primary handler fails.
 */
class FailingHandler extends AbstractHandler
{
    public function handle(LogRecord $record): bool
    {
        throw new \RuntimeException('The transport is down.');
    }
}
