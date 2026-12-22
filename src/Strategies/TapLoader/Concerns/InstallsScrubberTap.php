<?php

namespace YorCreative\Scrubber\Strategies\TapLoader\Concerns;

use Illuminate\Config\Repository;
use YorCreative\Scrubber\Handlers\ScrubberTap;

trait InstallsScrubberTap
{
    /**
     * Add ScrubberTap to a channel's taps, after the ones the application
     * already lists, which keep their order. A channel listing it already --
     * the application did, or the loaders ran before -- is left as it is.
     */
    protected function installTap(Repository $config, string $channel): void
    {
        $key = "logging.channels.$channel.tap";
        $taps = $config->get($key) ?? [];
        $taps = is_array($taps) ? array_values($taps) : [$taps];

        foreach ($taps as $tap) {
            if ($this->isScrubberTap($tap)) {
                return;
            }
        }

        $taps[] = ScrubberTap::class;

        $config->set($key, $taps);
    }

    /**
     * Laravel lists a tap as "Class" or "Class:arguments".
     */
    private function isScrubberTap(mixed $tap): bool
    {
        if (! is_string($tap)) {
            return false;
        }

        return ltrim(explode(':', $tap, 2)[0], '\\') === ScrubberTap::class;
    }
}
