<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Handler\TestHandler;

/**
 * Takes batches as they arrive, without running its processors, the way
 * Monolog's Elasticsearch, Elastica and Loggly handlers send a batch.
 */
class BatchBypassHandler extends TestHandler
{
    public function handleBatch(array $records): void
    {
        foreach ($records as $record) {
            $this->write($record);
        }
    }
}
