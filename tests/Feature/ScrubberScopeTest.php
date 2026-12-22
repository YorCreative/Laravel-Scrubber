<?php

namespace YorCreative\Scrubber\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use RuntimeException;
use YorCreative\Scrubber\Events\SensitiveDataDetected;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Interfaces\RegexCollectionInterface;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Services\ScrubberService;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\Fixtures\ScopeProbeJob;
use YorCreative\Scrubber\Tests\Fixtures\StubSecretProvider;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Statistics and the event context belong to one request or job: a queue
 * worker or Octane runs many in one process, and none may see another's. The
 * pattern-warning throttle and the strict-mode retry window are process-wide
 * on purpose, and outlive those scopes.
 */
#[Group('Feature')]
class ScrubberScopeTest extends TestCase
{
    private array $originalProviders;

    private string $errorLog;

    protected function setUp(): void
    {
        parent::setUp();

        // Two patterns whose sample values match nothing else, so hit counts
        // are exact.
        config()->set('scrubber.regex_loader', ['GoogleApi', 'SlackToken']);
        config()->set('scrubber.config_loader', []);
        app()->forgetInstance(RegexRepository::class);
        config()->set('scrubber.events.enabled', true);
        ScopeProbeJob::reset();
        $this->originalProviders = SecretService::$providers;
        $this->errorLog = tempnam(sys_get_temp_dir(), 'scrubber-scope-error-log-');
    }

    protected function tearDown(): void
    {
        ScopeProbeJob::reset();
        SecretService::$providers = $this->originalProviders;
        StubSecretProvider::reset();
        @unlink($this->errorLog);

        parent::tearDown();
    }

    private function key(): string
    {
        return app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString();
    }

    private function slackToken(): string
    {
        return app(RegexRepository::class)->getRegexCollection()->get('slack_token')->getTestableString();
    }

    /**
     * Every SensitiveDataDetected event's context, in the order they fired.
     *
     * @return \ArrayObject<int, string>
     */
    private function recordContexts(): \ArrayObject
    {
        $contexts = new \ArrayObject;
        Event::listen(SensitiveDataDetected::class, fn (SensitiveDataDetected $event) => $contexts[] = $event->context);

        return $contexts;
    }

    // --- Queue worker ------------------------------------------------------

    /**
     * A database queue on an in-memory SQLite connection, so a real worker
     * can run real jobs in this process.
     */
    private function useDatabaseQueue(): void
    {
        config()->set('database.connections.scope_probe', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        config()->set('queue.connections.scope_probe', [
            'driver' => 'database',
            'connection' => 'scope_probe',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
        ]);
        config()->set('queue.failed.driver', 'null');

        Schema::connection('scope_probe')->create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    /**
     * Run Laravel's own queue worker -- the one queue:work runs -- until the
     * queue is empty.
     */
    private function work(): void
    {
        $failures = [];
        Event::listen(JobFailed::class, function (JobFailed $event) use (&$failures) {
            $failures[] = get_class($event->exception).': '.$event->exception->getMessage();
        });

        $status = app('queue.worker')->daemon('scope_probe', 'default', new WorkerOptions(timeout: 0, sleep: 0, stopWhenEmpty: true));

        $this->assertSame(0, $status);
        $this->assertSame([], $failures);
    }

    public function test_two_jobs_in_one_queue_worker_see_their_own_stats_and_context(): void
    {
        $this->scrubbedLogChannel();
        $this->useDatabaseQueue();
        $content = 'key '.$this->key();
        Event::listen(SensitiveDataDetected::class, function (SensitiveDataDetected $event) {
            ScopeProbeJob::$contexts[ScopeProbeJob::$current][] = $event->context;
        });

        // Whatever ran in this process before the worker took its first job.
        ScopeProbeJob::$current = 'before';
        Scrubber::processMessage($content);
        $this->assertGreaterThan(0, Scrubber::getStats()['total_scrubs']);

        Queue::connection('scope_probe')->push(new ScopeProbeJob('first', $content, leaveContext: 'left-by-first'));
        Queue::connection('scope_probe')->push(new ScopeProbeJob('second', $content));

        $this->work();

        $this->assertSame(['first', 'second'], array_keys(ScopeProbeJob::$stats));
        $this->assertSame(['total_scrubs' => 2, 'patterns_matched' => ['GoogleApi' => 2]], ScopeProbeJob::$stats['first']);
        $this->assertSame(ScopeProbeJob::$stats['first'], ScopeProbeJob::$stats['second'], 'The second job saw the first job\'s statistics.');
        $this->assertSame(['log', 'manual'], ScopeProbeJob::$contexts['first']);
        $this->assertSame(['log', 'manual'], ScopeProbeJob::$contexts['second'], 'The second job saw the context the first left set.');
    }

    // --- Octane ------------------------------------------------------------

    public function test_two_octane_requests_see_their_own_stats_and_context(): void
    {
        $this->scrubbedLogChannel();
        $contexts = $this->recordContexts();
        $content = 'key '.$this->key();

        $request = function (?string $leaveContext = null) use ($content, $contexts) {
            $contexts->exchangeArray([]);
            Log::info($content);
            Scrubber::processMessage($content);
            $seen = [Scrubber::getStats(), $contexts->getArrayCopy()];

            if ($leaveContext !== null) {
                ScrubberService::setContext($leaveContext);
            }

            return $seen;
        };

        $first = $request('left-by-first');
        // What Octane's FlushTemporaryContainerInstances listener does
        // between requests.
        app()->forgetScopedInstances();
        $second = $request();

        $this->assertSame([['total_scrubs' => 2, 'patterns_matched' => ['GoogleApi' => 2]], ['log', 'manual']], $first);
        $this->assertSame($first, $second, 'The second request saw the first request\'s statistics or context.');
    }

    public function test_reset_stats_still_clears_the_current_scope(): void
    {
        Scrubber::processMessage('key '.$this->key());
        $this->assertSame(1, Scrubber::getStats()['total_scrubs']);

        Scrubber::resetStats();

        $this->assertSame(['total_scrubs' => 0, 'patterns_matched' => []], Scrubber::getStats());
        $this->assertSame(['total_scrubs' => 0, 'patterns_matched' => []], ScrubberService::getStats());
    }

    // --- Event context -----------------------------------------------------

    public function test_logging_inside_an_event_listener_restores_the_log_context(): void
    {
        $this->scrubbedLogChannel();
        $contexts = new \ArrayObject;
        $nested = false;
        Event::listen(SensitiveDataDetected::class, function (SensitiveDataDetected $event) use ($contexts, &$nested) {
            $contexts[] = $event->patternName.':'.$event->context;

            if (! $nested) {
                $nested = true;
                Log::info('the listener logs '.$this->key());
                $contexts[] = 'nested log done';
            }
        });

        Log::info('key '.$this->key().' token '.$this->slackToken());
        Scrubber::processMessage('key '.$this->key());

        $this->assertSame([
            'GoogleApi:log',
            'GoogleApi:log',
            'nested log done',
            'SlackToken:log',
            'GoogleApi:manual',
        ], $contexts->getArrayCopy());
    }

    public function test_a_logged_record_restores_the_context_the_application_set(): void
    {
        $this->scrubbedLogChannel();
        $contexts = $this->recordContexts();

        ScrubberService::setContext('audit');
        Log::info('key '.$this->key());
        Scrubber::processMessage('key '.$this->key());
        ScrubberService::resetContext();
        Scrubber::processMessage('key '.$this->key());

        $this->assertSame(['log', 'audit', 'manual'], $contexts->getArrayCopy());
    }

    public function test_a_listener_failure_during_a_log_is_contained_and_the_application_context_restored(): void
    {
        $this->scrubbedLogChannel();
        $contexts = $this->recordContexts();
        Event::listen(SensitiveDataDetected::class, function (SensitiveDataDetected $event) {
            if ($event->context === 'log') {
                throw new RuntimeException('listener failure');
            }
        });

        ScrubberService::setContext('audit');
        Log::info('key '.$this->key());
        Scrubber::processMessage('key '.$this->key());

        $this->assertSame(['log', 'audit'], $contexts->getArrayCopy());
    }

    public function test_with_context_restores_the_earlier_context_when_its_callback_throws(): void
    {
        $contexts = $this->recordContexts();
        ScrubberService::setContext('audit');

        try {
            ScrubberService::withContext('log', function () {
                Scrubber::processMessage('key '.$this->key());

                throw new RuntimeException('callback failure');
            });
            $this->fail('The callback\'s exception did not propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('callback failure', $e->getMessage());
        }

        Scrubber::processMessage('key '.$this->key());

        $this->assertSame(['log', 'audit'], $contexts->getArrayCopy());
    }

    public function test_nested_with_context_calls_restore_each_outer_context_when_the_inner_one_throws(): void
    {
        $contexts = $this->recordContexts();

        ScrubberService::withContext('outer', function () {
            try {
                ScrubberService::withContext('inner', fn () => throw new RuntimeException('inner failure'));
            } catch (RuntimeException) {
            }

            Scrubber::processMessage('key '.$this->key());
        });
        Scrubber::processMessage('key '.$this->key());

        $this->assertSame(['outer', 'manual'], $contexts->getArrayCopy());
    }

    // --- Public API --------------------------------------------------------

    public function test_the_public_stats_api_is_unchanged(): void
    {
        $signatures = [
            [Scrubber::class, 'getStats', [], 'array'],
            [Scrubber::class, 'resetStats', [], 'void'],
            [ScrubberService::class, 'getStats', [], 'array'],
            [ScrubberService::class, 'resetStats', [], 'void'],
            [ScrubberService::class, 'setContext', ['string $context'], 'void'],
            [ScrubberService::class, 'resetContext', [], 'void'],
        ];

        foreach ($signatures as [$class, $method, $parameters, $return]) {
            $reflection = new ReflectionMethod($class, $method);

            $this->assertTrue($reflection->isPublic() && $reflection->isStatic(), "$class::$method is no longer public static.");
            $this->assertSame($return, (string) $reflection->getReturnType(), "$class::$method changed its return type.");
            $this->assertSame($parameters, array_map(
                fn (\ReflectionParameter $parameter) => $parameter->getType().' $'.$parameter->getName(),
                $reflection->getParameters()
            ), "$class::$method changed its parameters.");
        }

        Scrubber::resetStats();
        Scrubber::processMessage(['a' => 'key '.$this->key(), 'b' => 'token '.$this->slackToken()]);

        $this->assertSame(['total_scrubs' => 2, 'patterns_matched' => ['GoogleApi' => 1, 'SlackToken' => 1]], Scrubber::getStats());
        $this->assertSame(Scrubber::getStats(), ScrubberService::getStats());
    }

    // --- Process-wide state ------------------------------------------------

    private function failingPattern(): RegexCollectionInterface
    {
        return new class implements RegexCollectionInterface
        {
            public function isSecret(): bool
            {
                return false;
            }

            public function getPattern(): string
            {
                return '(unclosed';
            }

            public function getTestableString(): string
            {
                return '';
            }
        };
    }

    /**
     * @return list<string>
     */
    private function errorLogLines(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents($this->errorLog))));
    }

    public function test_the_pattern_warning_throttle_survives_a_scope_reset(): void
    {
        $useBrokenPattern = fn () => app()->instance(RegexRepository::class, new RegexRepository(collect(['broken' => $this->failingPattern()])));
        ini_set('error_log', $this->errorLog);

        $useBrokenPattern();
        $this->assertSame('**redacted**', Scrubber::processMessage('first job'));
        $this->assertCount(1, $this->errorLogLines());

        // A queue worker forgets scoped instances, the repository among
        // them, before every job; Octane does on every request.
        app()->forgetScopedInstances();
        $useBrokenPattern();
        $this->assertSame('**redacted**', Scrubber::processMessage('second job'));
        $this->assertCount(1, $this->errorLogLines(), 'A scope reset restarted the hourly warning throttle.');

        $this->travel(3601)->seconds();
        app()->forgetScopedInstances();
        $useBrokenPattern();
        Scrubber::processMessage('an hour later');
        $this->assertCount(2, $this->errorLogLines());
    }

    public function test_the_strict_retry_window_survives_a_scope_reset(): void
    {
        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set('scrubber.secret_manager.retry_after', 30);
        foreach (array_keys(SecretService::$providers) as $provider) {
            config()->set("scrubber.secret_manager.providers.{$provider}.enabled", false);
        }
        SecretService::$providers['stub'] = StubSecretProvider::class;
        StubSecretProvider::reset();
        StubSecretProvider::$entries = fn () => throw new RuntimeException('provider down');
        config()->set('scrubber.secret_manager.providers.stub', ['enabled' => true, 'keys' => ['*']]);
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);

        $failure = function (): SecretProviderException {
            try {
                app(RegexRepository::class);
            } catch (SecretProviderException $e) {
                return $e;
            }

            $this->fail('Expected a SecretProviderException.');
        };

        $failure();
        $this->assertSame(1, StubSecretProvider::$calls);

        app()->forgetScopedInstances();
        $this->travel(10)->seconds();

        $this->assertStringContainsString('secrets failed to load 10s ago', $failure()->getMessage());
        $this->assertSame(1, StubSecretProvider::$calls, 'A scope reset ended the retry window early.');

        $this->travel(21)->seconds();
        app()->forgetScopedInstances();
        $failure();
        $this->assertSame(2, StubSecretProvider::$calls);
    }
}
