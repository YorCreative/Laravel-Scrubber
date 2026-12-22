<?php

namespace YorCreative\Scrubber\Support;

/**
 * The scrubbing statistics and event context of one request or job.
 *
 * Bound as a scoped instance, so it lives as long as the current request or
 * job: a queue worker (queue:work, Horizon) forgets scoped instances before
 * each job, and Octane on each request. Under PHP-FPM a process serves one
 * request at a time and starts each with fresh state.
 *
 * The pattern-failure report throttle (ScrubberService) and the strict-mode
 * retry window (SecretLoader) are deliberately not held here: they are
 * process-wide, so a long-lived worker neither repeats a warning every job
 * nor calls a failing provider again every job.
 *
 * @internal Use Scrubber::getStats() and ScrubberService's context methods.
 */
final class ScrubberState
{
    public const MANUAL = 'manual';

    private int $totalScrubs = 0;

    /**
     * @var array<string, int>
     */
    private array $patternsMatched = [];

    private string $context = self::MANUAL;

    /**
     * @return array{total_scrubs: int, patterns_matched: array<string, int>}
     */
    public function stats(): array
    {
        return [
            'total_scrubs' => $this->totalScrubs,
            'patterns_matched' => $this->patternsMatched,
        ];
    }

    public function recordHits(string $patternName, int $hits): void
    {
        $this->totalScrubs += $hits;
        $this->patternsMatched[$patternName] = ($this->patternsMatched[$patternName] ?? 0) + $hits;
    }

    public function resetStats(): void
    {
        $this->totalScrubs = 0;
        $this->patternsMatched = [];
    }

    public function context(): string
    {
        return $this->context;
    }

    /**
     * @return string the context it replaces
     */
    public function setContext(string $context): string
    {
        $previous = $this->context;
        $this->context = $context;

        return $previous;
    }
}
