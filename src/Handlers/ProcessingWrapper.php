<?php

namespace YorCreative\Scrubber\Handlers;

use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\GroupHandler;
use Monolog\Handler\HandlerInterface;
use Monolog\LogRecord;

/**
 * Gives one handler a processor stack it lacks, or one in place of a stack
 * that refused the scrubber, so the scrubber can run in front of it -- after
 * any processors taken off that stack. Unlike a plain GroupHandler, it reports the wrapped handler's
 * own bubbling decision, so a handler that stops records going further still
 * does, and it forwards the handler's formatter, as Monolog's HandlerWrapper
 * does, so code that reads or sets it after the tap still can.
 *
 * @internal
 */
class ProcessingWrapper extends GroupHandler implements FormattableHandlerInterface
{
    /**
     * @param  callable[]  $processors  run, in this order, before the handler
     * @param  bool  $onlyHandled  pass on, and process, only the records the
     *                             handler handles, as its own processor stack
     *                             would: set when $processors were taken off it
     */
    public function __construct(HandlerInterface $handler, array $processors = [], private bool $onlyHandled = false)
    {
        parent::__construct([$handler]);

        $this->processors = array_values($processors);
    }

    public function handle(LogRecord $record): bool
    {
        // A group passes every record on without asking, and Monolog asks
        // only until a handler has taken one.
        if ($this->onlyHandled && ! $this->handlers[0]->isHandling($record)) {
            return false;
        }

        if (\count($this->processors) > 0) {
            $record = $this->processRecord($record);
        }

        return $this->handlers[0]->handle($record);
    }

    public function handleBatch(array $records): void
    {
        if ($this->onlyHandled) {
            $records = array_values(array_filter($records, fn (LogRecord $record) => $this->handlers[0]->isHandling($record)));

            if ($records === []) {
                return;
            }
        }

        parent::handleBatch($records);
    }

    public function setFormatter(FormatterInterface $formatter): HandlerInterface
    {
        if ($this->handlers[0] instanceof FormattableHandlerInterface) {
            $this->handlers[0]->setFormatter($formatter);

            return $this;
        }

        throw new \LogicException('The wrapped handler does not implement '.FormattableHandlerInterface::class);
    }

    public function getFormatter(): FormatterInterface
    {
        if ($this->handlers[0] instanceof FormattableHandlerInterface) {
            return $this->handlers[0]->getFormatter();
        }

        throw new \LogicException('The wrapped handler does not implement '.FormattableHandlerInterface::class);
    }
}
