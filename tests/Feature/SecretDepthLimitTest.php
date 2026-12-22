<?php

namespace YorCreative\Scrubber\Tests\Feature;

use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Mockery;
use Monolog\Formatter\NormalizerFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Clients\GoogleSecretManagerClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretDepthLimitException;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\SecretValueExtractor;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\TestCase;

class SecretDepthLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set('scrubber.secret_manager.retry_after', 30);
        foreach (array_keys(SecretService::$providers) as $provider) {
            config()->set("scrubber.secret_manager.providers.{$provider}.enabled", false);
        }
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);
    }

    public static function providerSelections(): iterable
    {
        foreach (['aws', 'azure', 'google', 'vault', 'gitlab'] as $provider) {
            foreach (['key', 'wildcard'] as $selection) {
                yield "{$provider}-{$selection}" => [$provider, $selection];
            }
        }
        // A secret listed beside a directory of the same name.
        yield 'vault-beside-directory' => ['vault', 'beside-directory'];
    }

    #[DataProvider('providerSelections')]
    public function test_strict_nesting_failure_keeps_its_reason_without_secret_values(string $provider, string $selection): void
    {
        config()->set("scrubber.secret_manager.providers.{$provider}.enabled", true);
        config()->set("scrubber.secret_manager.providers.{$provider}.keys", $selection === 'key' ? ['bundle'] : ['*']);

        $data = ['password' => 'unloaded-secret-47c9'];
        for ($depth = 0; $depth < SecretValueExtractor::MAX_DEPTH; $depth++) {
            $data = ['nested' => $data];
        }
        $data['shallow'] = 'loaded-secret-58d0';

        if ($provider === 'gitlab') {
            $variable = ['key' => 'bundle', 'value' => json_encode($data)];
            $this->createGitlabClientMock([new Response(200, [], json_encode($selection === 'key' ? $variable : [$variable]))]);
        } else {
            $clientClass = match ($provider) {
                'aws' => AwsSecretsManagerClient::class,
                'azure' => AzureKeyVaultClient::class,
                'google' => GoogleSecretManagerClient::class,
                'vault' => VaultClient::class,
            };
            $client = Mockery::mock($clientClass);
            if ($selection === 'wildcard') {
                $metadata = match ($provider) {
                    'aws' => [['Name' => 'bundle']],
                    'vault' => ['bundle'],
                    default => [['name' => 'bundle']],
                };
                $client->shouldReceive('listSecrets')->once()->andReturn($metadata);
            } elseif ($selection === 'beside-directory') {
                // Strict mode stops at the secret, before the directory.
                $client->shouldReceive('listSecrets')->with('')->once()->andReturn(['bundle', 'bundle/']);
            }
            $client->shouldReceive($provider === 'vault' ? 'getSecret' : 'getSecretValue')
                ->with('bundle')->once()
                ->andReturn($provider === 'vault' ? $data : ['name' => 'bundle', 'value' => json_encode($data)]);
            $this->instance($clientClass, $client);
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                app(RegexRepository::class);
                $this->fail('Expected a depth-limit failure, including during backoff.');
            } catch (SecretProviderException $e) {
                $diagnostic = $attempt === 0 ? $e : $e->getPrevious();
                $this->assertInstanceOf(SecretProviderException::class, $diagnostic);
                // The secret and its provider, never the JSON field names.
                $this->assertStringContainsString("secret 'bundle' from provider {$provider}", $diagnostic->getMessage());
                $this->assertStringNotContainsString('bundle.nested', $diagnostic->getMessage());
                $this->assertStringContainsString('maximum nesting depth of 10', $diagnostic->getMessage());
                $this->assertNull($diagnostic->getPrevious());
                $this->assertStringNotContainsString('unloaded-secret-47c9', (string) $e);
                $this->assertStringNotContainsString('loaded-secret-58d0', (string) $e);

                $record = $this->getTestLogRecord(new \DateTimeImmutable, 'Secret loading failed', ['exception' => $e]);
                $normalized = json_encode((new NormalizerFormatter)->format($record)['context'], JSON_THROW_ON_ERROR);
                $this->assertStringContainsString('maximum nesting depth of 10', $normalized);
                $this->assertStringNotContainsString('unloaded-secret-47c9', $normalized);
                $this->assertStringNotContainsString('loaded-secret-58d0', $normalized);
            }
        }
    }

    public function test_strict_vault_directory_failure_keeps_its_reason_through_the_loader(): void
    {
        config()->set('scrubber.secret_manager.providers.vault.enabled', true);
        $client = Mockery::mock(VaultClient::class);
        for ($depth = 0; $depth < 10; $depth++) {
            $client->shouldReceive('listSecrets')->with(rtrim(str_repeat('level/', $depth), '/'))
                ->once()->andReturn(['level/']);
        }
        $this->instance(VaultClient::class, $client);

        $this->expectException(SecretProviderException::class);
        $this->expectExceptionMessage('maximum directory depth of 10');

        app(RegexRepository::class);
    }

    public function test_continue_mode_redacts_the_raw_value_of_a_secret_whose_leaves_are_all_too_deep(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', true);

        $data = ['password' => 'unloaded-secret-47c9'];
        for ($depth = 0; $depth < SecretValueExtractor::MAX_DEPTH; $depth++) {
            $data = ['nested' => $data];
        }
        $raw = json_encode($data);
        $this->createGitlabClientMock([
            new Response(200, [], json_encode([['key' => 'bundle', 'value' => $raw]], JSON_THROW_ON_ERROR)),
        ]);

        $this->assertSame('leaked: **redacted**', Scrubber::processMessage('leaked: '.$raw));
    }

    public function test_json_decoder_depth_failure_blocks_logging_and_preserves_the_reason_during_backoff(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', true);
        $raw = str_repeat('{"nested":', 512).'{"password":"unloaded-secret-47c9"}'.str_repeat('}', 512);
        $this->createGitlabClientMock([
            new Response(200, [], json_encode([['key' => 'bundle', 'value' => $raw]], JSON_THROW_ON_ERROR)),
        ]);
        $handler = $this->scrubbedLogChannel();

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                Log::info('password=unloaded-secret-47c9');
                $this->fail('Expected a depth-limit failure instead of emitting a record.');
            } catch (SecretProviderException $e) {
                $diagnostic = $attempt === 0 ? $e : $e->getPrevious();
                $this->assertInstanceOf(SecretDepthLimitException::class, $diagnostic);
                $this->assertSame('bundle', $diagnostic->path);
                $this->assertSame(SecretValueExtractor::DECODER_MAX_DEPTH, $diagnostic->maxDepth);
                $this->assertStringContainsString('could not be decoded', $diagnostic->getMessage());
                $this->assertNull($diagnostic->getPrevious());
                $this->assertStringNotContainsString('unloaded-secret-47c9', $e->getMessage());
            }
        }

        $this->assertSame([], $handler->getRecords());
    }
}
