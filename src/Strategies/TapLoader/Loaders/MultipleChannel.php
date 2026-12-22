<?php

namespace YorCreative\Scrubber\Strategies\TapLoader\Loaders;

use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Config;
use YorCreative\Scrubber\Strategies\TapLoader\Concerns\InstallsScrubberTap;
use YorCreative\Scrubber\Strategies\TapLoader\TapLoaderInterface;

class MultipleChannel implements TapLoaderInterface
{
    use InstallsScrubberTap;

    public function canLoad(): bool
    {
        $channels = Config::get('scrubber.tap_channels');

        if (! $channels || ! is_array($channels)) {
            return false;
        }

        return ! in_array('*', Config::get('scrubber.tap_channels'))
            && count(Config::get('scrubber.tap_channels')) > 1;
    }

    public function load(Repository $config): void
    {
        foreach (Config::get('scrubber.tap_channels') as $channel) {
            $this->installTap($config, $channel);
        }
    }
}
