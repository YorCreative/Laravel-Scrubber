<?php

namespace YorCreative\Scrubber\Tests\Feature;

use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use LogicException;
use Mockery;
use Monolog\Handler\HandlerWrapper;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Clients\GoogleSecretManagerClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Handlers\ScrubberTap;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\TestCase;

class SecurityRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', true);
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);
    }

    private function gitlabValue(string $value): void
    {
        $this->createGitlabClientMock([
            new Response(200, [], json_encode([['key' => 'DB', 'value' => $value]])),
        ]);
    }

    public function test_original_json_secret_remains_redacted(): void
    {
        $raw = json_encode(['password' => 'pass\\word-zyx-9842']);
        $this->gitlabValue($raw);
        $handler = $this->scrubbedLogChannel();
        Log::info($raw);
        $this->assertSame('**redacted**', $handler->getRecords()[0]->message);
        $this->assertSame('**redacted**', Scrubber::processMessage('pass\\word-zyx-9842'));
    }

    public function test_forwarding_wrappers_install_only_one_leaf_processor(): void
    {
        $this->gitlabValue('redacted');
        $leaf = new TestHandler;
        $logger = new Logger('test', [new HandlerWrapper(new HandlerWrapper($leaf))]);
        (new ScrubberTap)($logger);
        (new ScrubberTap)(new Logger('shared', [$leaf]));
        (new ScrubberTap)($logger);
        $logger->info('redacted');
        $this->assertSame('**redacted**', $leaf->getRecords()[0]->message);
        $count = 0;
        try {
            while (true) {
                $leaf->popProcessor();
                $count++;
            }
        } catch (LogicException) {
        }
        $this->assertSame(1, $count);
    }

    public static function providerFailures(): array
    {
        $cases = [];
        foreach (['aws', 'azure', 'google', 'vault'] as $provider) {
            foreach ([false, true] as $listing) {
                $cases[$provider.($listing ? '-list' : '-value')] = [$provider, $listing];
            }
        }

        return $cases;
    }

    #[DataProvider('providerFailures')]
    public function test_failed_secret_value_is_absent_from_provider_warning(string $provider, bool $listing): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set("scrubber.secret_manager.providers.{$provider}.enabled", true);
        $clients = [
            'aws' => AwsSecretsManagerClient::class,
            'azure' => AzureKeyVaultClient::class,
            'google' => GoogleSecretManagerClient::class,
            'vault' => VaultClient::class,
        ];
        $client = Mockery::mock($clients[$provider]);
        $failure = new RuntimeException('Remote response contained password=unloaded-secret-47c9');
        if ($listing) {
            $client->shouldReceive('listSecrets')->once()->andThrow($failure);
        } else {
            $metadata = match ($provider) {
                'aws' => [['Name' => 'failed-secret']],
                'vault' => ['failed-secret'],
                default => [['name' => 'failed-secret']],
            };
            $client->shouldReceive('listSecrets')->once()->andReturn($metadata);
            $client->shouldReceive($provider === 'vault' ? 'getSecret' : 'getSecretValue')
                ->with('failed-secret')->once()->andThrow($failure);
        }
        $this->instance($clients[$provider], $client);
        $handler = $this->scrubbedLogChannel();
        Log::info('hello');
        $messages = array_map(fn ($record) => $record->message, $handler->getRecords());
        $this->assertStringNotContainsString('password=unloaded-secret-47c9', implode("\n", $messages));
        $this->assertCount(2, $messages);
        $warnings = array_values(array_filter($handler->getRecords(), fn ($record) => $record->level === Level::Warning));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString($provider, strtolower($warnings[0]->message));
        $this->assertStringContainsString('RuntimeException', $warnings[0]->message);
        if ($provider === 'vault' && $listing) {
            $this->assertSame('Scrubber: failed to list secrets from provider vault: RuntimeException', $warnings[0]->message);
        }
    }

    public function test_explicit_json_secret_keeps_its_raw_and_decoded_patterns(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['DB']);
        $raw = json_encode(['password' => 'pass\\word-zyx-9842']);
        $this->createGitlabClientMock([
            new Response(200, [], json_encode(['key' => 'DB', 'value' => $raw])),
        ]);
        $this->assertSame('**redacted**', Scrubber::processMessage($raw));
        $this->assertSame('**redacted**', Scrubber::processMessage('pass\\word-zyx-9842'));
    }
}
