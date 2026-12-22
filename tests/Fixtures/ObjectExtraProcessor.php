<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Adds arbitrary values -- objects included -- to a record's extra, the way
 * an application processor attaching request state might.
 */
class ObjectExtraProcessor implements ProcessorInterface
{
    public static array $extra = [];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(extra: [...$record->extra, ...self::$extra]);
    }
}
