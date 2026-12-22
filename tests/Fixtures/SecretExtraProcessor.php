<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Adds a sensitive value to a record's extra, the way an application processor
 * enriching records with request metadata might.
 */
class SecretExtraProcessor implements ProcessorInterface
{
    public static string $value = '';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(extra: [...$record->extra, 'api_key' => self::$value]);
    }
}
