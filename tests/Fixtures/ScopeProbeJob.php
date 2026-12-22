<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Services\ScrubberService;

/**
 * A queued job that logs and scrubs the same content once each, then records
 * the statistics it sees. A test collects the SensitiveDataDetected events
 * under $current, the job running when they fired.
 */
class ScopeProbeJob implements ShouldQueue
{
    use Queueable;

    public static ?string $current = null;

    /**
     * @var array<string, array{total_scrubs: int, patterns_matched: array<string, int>}>
     */
    public static array $stats = [];

    /**
     * @var array<string, list<string>> event contexts, by job
     */
    public static array $contexts = [];

    public static function reset(): void
    {
        self::$current = null;
        self::$stats = [];
        self::$contexts = [];
    }

    /**
     * @param  string|null  $leaveContext  set as the context when the job ends,
     *                                     and never reset, as a careless job might
     */
    public function __construct(
        public string $name,
        public string $content,
        public ?string $leaveContext = null,
    ) {}

    public function handle(): void
    {
        self::$current = $this->name;
        self::$contexts[$this->name] = [];

        Log::info($this->content);
        Scrubber::processMessage($this->content);

        self::$stats[$this->name] = Scrubber::getStats();

        if ($this->leaveContext !== null) {
            ScrubberService::setContext($this->leaveContext);
        }
    }
}
