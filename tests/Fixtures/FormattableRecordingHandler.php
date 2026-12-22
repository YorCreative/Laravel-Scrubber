<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\HandlerInterface;

/**
 * A handler with a formatter but no processor stack, so the tap wraps it and
 * the wrapper has a formatter to forward.
 */
class FormattableRecordingHandler extends RecordingHandler implements FormattableHandlerInterface
{
    public ?FormatterInterface $formatter = null;

    public function setFormatter(FormatterInterface $formatter): HandlerInterface
    {
        $this->formatter = $formatter;

        return $this;
    }

    public function getFormatter(): FormatterInterface
    {
        return $this->formatter ??= new LineFormatter;
    }
}
