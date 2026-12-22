<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Handler\HandlerInterface;
use Monolog\LogRecord;

/**
 * A handler written directly against HandlerInterface, so it has no processor
 * stack of its own -- the shape of a minimal custom handler.
 */
class RecordingHandler implements HandlerInterface
{
    /** @var LogRecord[] */
    public static array $records = [];

    public static bool $bubble = true;

    public function isHandling(LogRecord $record): bool
    {
        return true;
    }

    public function handle(LogRecord $record): bool
    {
        self::$records[] = $record;

        return ! self::$bubble;
    }

    public function handleBatch(array $records): void
    {
        foreach ($records as $record) {
            $this->handle($record);
        }
    }

    public function close(): void {}
}
