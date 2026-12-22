<?php

namespace YorCreative\Scrubber\Tests\Feature;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Handlers\ScrubberTap;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Support\LogRecordFactory;
use YorCreative\Scrubber\Tests\Fixtures\PushesSecretExtraTap;
use YorCreative\Scrubber\Tests\Fixtures\SecretExtraProcessor;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('ScrubLog')]
#[Group('Feature')]
class ScrubLogExtraTest extends TestCase
{
    private string $key;

    private string $redacted;

    protected function setUp(): void
    {
        parent::setUp();

        $this->key = app(RegexRepository::class)->getRegexCollection()->get('google_api')->getTestableString();
        $this->redacted = config('scrubber.redaction');
    }

    public function test_it_redacts_secrets_in_log_record_extra(): void
    {
        $datetime = new \DateTimeImmutable('2022-08-15T22:12:32+00:00');
        $record = LogRecordFactory::buildRecord($datetime, 'test_channel', 200, 'hello', [], [
            'nested' => ['key' => $this->key],
            'request_id' => 'abc-123',
            'count' => 42,
        ]);

        $scrubbed = Scrubber::processMessage($record);

        $this->assertSame($this->redacted, $scrubbed->extra['nested']['key']);
        $this->assertSame('abc-123', $scrubbed->extra['request_id']);
        $this->assertSame(42, $scrubbed->extra['count']);
        $this->assertEquals($datetime, $scrubbed->datetime);
        $this->assertSame('test_channel', $scrubbed->channel);
        $this->assertSame(200, $scrubbed->level->value);
    }

    public function test_it_redacts_extra_added_by_channel_processors(): void
    {
        SecretExtraProcessor::$value = $this->key;
        $handler = $this->scrubbedLogChannel(processors: [SecretExtraProcessor::class]);

        Log::info('hello');

        $this->assertSame($this->redacted, $handler->getRecords()[0]->extra['api_key']);
    }

    public function test_it_redacts_laravel_context_in_extra(): void
    {
        $handler = $this->scrubbedLogChannel();
        Context::add('api_key', $this->key);

        Log::info('hello');

        $this->assertSame($this->redacted, $handler->getRecords()[0]->extra['api_key']);
    }

    public function test_it_redacts_extra_from_handler_processors_registered_before_the_tap(): void
    {
        SecretExtraProcessor::$value = $this->key;
        $handler = $this->scrubbedLogChannel(taps: [PushesSecretExtraTap::class, ScrubberTap::class]);

        Log::info('hello');

        $this->assertSame($this->redacted, $handler->getRecords()[0]->extra['api_key']);
    }
}
