<?php

namespace YorCreative\Scrubber\Tests\Fixtures;

use Closure;
use Monolog\Logger;

/**
 * A custom channel whose handlers a test builds, so the tap meets
 * wrappers it did not create.
 */
class WrappedChannelFactory
{
    public static ?Closure $build = null;

    public function __invoke(array $config): Logger
    {
        $handlers = (self::$build)();

        return new Logger('wrapped', is_array($handlers) ? $handlers : [$handlers]);
    }
}
