<?php

namespace YorCreative\Scrubber\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use YorCreative\Scrubber\Clients\GitLabClient;
use YorCreative\Scrubber\Handlers\ScrubberTap;
use YorCreative\Scrubber\ScrubberServiceProvider;
use YorCreative\Scrubber\Services\ScrubberService;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\SecretLoader;
use YorCreative\Scrubber\Support\LogRecordFactory;

class TestCase extends \Orchestra\Testbench\TestCase
{
    public array $record;

    public string $mockSecretsResponse;

    protected function setUp(): void
    {
        parent::setUp();

        // Process-wide state that would otherwise carry from one test to the next.
        SecretLoader::resetBackoff();
        ScrubberService::resetPatternFailures();
        SecretService::discardWarnings();
        SecretService::resetWarnings();

        $this->record = [
            'message' => 'hello, world.',
            'context' => [],
            'level' => 200,
            'level_name' => 'INFO',
            'datetime' => '2022-08-15T22:12:32.502986+00:00',
            'extra' => [],
        ];

        $this->mockSecretsResponse = $this->getMockFor('get_gitlab_variables');

        $this->createGitlabClientMock([
            new Response(200, [], $this->mockSecretsResponse),
        ]);
    }

    protected function getPackageProviders($app)
    {
        return [
            ScrubberServiceProvider::class,
        ];
    }

    public function createGitlabClientMock(array $responses)
    {
        $this->instance(
            GitLabClient::class,
            new GitLabClient(new Client(['handler' => new MockHandler($responses)]))
        );
    }

    protected function getMockFor($filename)
    {
        if (! Str::endsWith($filename, '.json')) {
            $filename .= '.json';
        }

        return file_get_contents(__DIR__.'/Mocks/'.$filename);
    }

    /**
     * Route the default log channel through a TestHandler with the given taps
     * and logger-level processors, and return the handler so tests can read
     * the records that were actually emitted.
     */
    protected function scrubbedLogChannel(array $taps = [ScrubberTap::class], array $processors = []): TestHandler
    {
        config()->set('logging.channels.scrubbed', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
            'tap' => $taps,
            'processors' => $processors,
        ]);
        config()->set('logging.default', 'scrubbed');

        Log::forgetChannel('scrubbed');

        return Log::channel('scrubbed')->getLogger()->getHandlers()[0];
    }

    protected function getTestLogRecord(\DateTimeImmutable $datetime, string $message, array $context): LogRecord
    {
        $channel = 'test_channel';
        $level = 200;
        $extra = [];

        return LogRecordFactory::buildRecord($datetime, $channel, $level, $message, $context, $extra);
    }
}
