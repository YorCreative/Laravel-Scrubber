<?php

namespace YorCreative\Scrubber\Strategies\TapLoader\Loaders;

use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Config;
use YorCreative\Scrubber\Strategies\TapLoader\Concerns\InstallsScrubberTap;
use YorCreative\Scrubber\Strategies\TapLoader\TapLoaderInterface;

class WildCardChannel implements TapLoaderInterface
{
    use InstallsScrubberTap;

    public function canLoad(): bool
    {
        $channels = Config::get('scrubber.tap_channels');

        if (! $channels || ! is_array($channels)) {
            return false;
        }

        return in_array('*', Config::get('scrubber.tap_channels'));
    }

    public function load(Repository $config): void
    {
        $channels = $config->get('logging.channels');

        foreach (array_keys((array) $channels) as $key) {
            $this->installTap($config, $key);
        }
    }
}
