<?php

namespace YorCreative\Scrubber\Strategies\ContentProcessingStrategy\Handlers;

use Monolog\LogRecord;
use YorCreative\Scrubber\Services\ScrubberService;
use YorCreative\Scrubber\Strategies\ContentProcessingStrategy\ContentProcessingStrategy;
use YorCreative\Scrubber\Strategies\ContentProcessingStrategy\ProcessHandlerContract;
use YorCreative\Scrubber\Strategies\ContentProcessingStrategy\Traits\ProcessArrayTrait;
use YorCreative\Scrubber\Support\LogRecordFactory;

class LogRecordContentHandler implements ProcessHandlerContract
{
    use ProcessArrayTrait;

    public function canProcess(mixed $content): bool
    {
        return $content instanceof LogRecord;
    }

    public function processContent(mixed $content): string|array|LogRecord
    {
        return ScrubberService::withDecryptedSecrets(fn () => $this->processRecord($content));
    }

    private function processRecord(LogRecord $content): LogRecord
    {
        $logRecordArr = $content->toArray();

        // Not empty(): a message of "0" can be a secret.
        $logRecordArr['message'] = ($message = $logRecordArr['message']) === ''
            ? $message
            : app(ContentProcessingStrategy::class)->processContent($logRecordArr['message']);

        $logRecordArr['context'] = empty($context = $logRecordArr['context'])
            ? []
            : app(ContentProcessingStrategy::class)->processContent($context);

        // Processors such as Laravel's Context integration write into extra,
        // so it carries application data just like context does.
        $logRecordArr['extra'] = empty($extra = $logRecordArr['extra'])
            ? []
            : app(ContentProcessingStrategy::class)->processContent($extra);

        return LogRecordFactory::buildRecord(
            $logRecordArr['datetime'],
            $logRecordArr['channel'],
            $logRecordArr['level'],
            $logRecordArr['message'],
            $logRecordArr['context'],
            $logRecordArr['extra']
        );
    }
}
