<?php

namespace YorCreative\Scrubber\Commands;

use Illuminate\Console\Command;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Services\ScrubberService;

class ValidateRegex extends Command
{
    protected $signature = 'scrubber:validate';

    protected $description = 'Validate all loaded regex patterns against their testable strings.';

    public function handle(): int
    {
        $regexRepository = app(RegexRepository::class);
        $collection = $regexRepository->getRegexCollection();

        if ($collection->isEmpty()) {
            $this->warn('No regex patterns loaded.');

            return self::SUCCESS;
        }

        $passed = 0;
        $failed = 0;
        $warned = 0;
        $rows = [];

        // Rows are labelled as pattern-failure reports in the error log label
        // them: by collection key, or "secret #N" for a secret, whose key can
        // hold arbitrary JSON field text.
        $labels = ScrubberService::patternLabels($collection);

        foreach ($collection as $identifier => $regexClass) {
            $label = $labels[$identifier];

            // Everything that can fail is inside the try, so one bad pattern --
            // a secret that no longer decrypts, say -- is reported as a row
            // instead of aborting the run.
            try {
                $testable = $regexClass->getTestableString();

                // Use the runtime matchers, which count what the scrubber would
                // redact: an empty match isn't a match, and a large literal
                // secret may exceed PCRE's pattern limit even though it can be
                // scrubbed safely.
                $literal = ScrubberService::literalOf($regexClass);
                $result = $literal !== null
                    ? RegexRepository::countLiteralMatches($literal, $testable)
                    : RegexRepository::countMatches(ScrubberService::resolvePattern($regexClass), $testable);

                if ($result === false) {
                    $rows[] = [$label, 'ERROR', preg_last_error_msg()];
                    $failed++;
                } elseif ($result > 0 && self::replacementLooksLikeBackreference($regexClass)) {
                    $rows[] = [$label, 'WARN', 'Replacement value contains a backreference token; replacement values are inserted literally'];
                    $passed++;
                    $warned++;
                } elseif ($result > 0) {
                    $rows[] = [$label, 'PASS', ''];
                    $passed++;
                } else {
                    $rows[] = [$label, 'FAIL', 'Pattern did not match testable string'];
                    $failed++;
                }
            } catch (\Throwable $e) {
                // The class only: a custom pattern's message can carry anything,
                // its testable string or a secret included.
                $rows[] = [$label, 'ERROR', 'Pattern could not be checked ('.ScrubberService::failureClass($e).')'];
                $failed++;
            }
        }

        $this->table(['Pattern', 'Status', 'Message'], $rows);
        $this->info("Results: {$passed} passed, {$failed} failed, ".count($collection).' total.');

        if ($warned > 0) {
            $this->warn("{$warned} replacement value(s) contain a backreference token (\$1, \\1, \${1}); replacement values are inserted literally, so the token will appear in the log as written.");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * A replacement written for preg_replace() -- "$1-****", "\1", "${1}" --
     * is inserted as given at runtime, so the log would carry the token itself.
     */
    private static function replacementLooksLikeBackreference(object $regexClass): bool
    {
        $replacement = method_exists($regexClass, 'getReplacementValue') ? $regexClass->getReplacementValue() : null;

        return is_string($replacement) && preg_match('/\$\{?\d{1,2}\}?|\\\\\d{1,2}/', $replacement) === 1;
    }
}
