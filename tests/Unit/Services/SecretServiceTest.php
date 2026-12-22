<?php

namespace YorCreative\Scrubber\Tests\Unit\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Mockery;
use Monolog\Formatter\NormalizerFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Clients\AzureKeyVaultClient;
use YorCreative\Scrubber\Clients\GitLabClient;
use YorCreative\Scrubber\Clients\GoogleSecretManagerClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\SecretManager\Providers\Gitlab;
use YorCreative\Scrubber\SecretManager\Providers\Vault;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretManager;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('SecretService')]
#[Group('Unit')]
class SecretServiceTest extends TestCase
{
    public function test_it_can_load_secrets_from_gitlab()
    {
        $secrets = SecretManager::getSecrets(Gitlab::class);

        $this->assertCount(2, $secrets);
        $this->assertInstanceOf(Secret::class, $secrets->first());

        $this->assertEquals(
            Secret::decrypt($secrets->first()->getVariable()),
            json_decode($this->mockSecretsResponse, true)[0]['value']
        );
    }

    public static function strictProviderFailures(): iterable
    {
        foreach (['aws', 'azure', 'google', 'vault', 'gitlab'] as $provider) {
            $operations = $provider === 'gitlab' ? ['list', 'key'] : ['list', 'value', 'key'];
            if ($provider === 'vault') {
                // A listed directory that cannot itself be listed.
                $operations[] = 'directory';
            }

            foreach ($operations as $operation) {
                yield "{$provider}-{$operation}-service" => [$provider, $operation, true];

                if ($operation !== 'list' || in_array($provider, ['vault', 'gitlab'])) {
                    yield "{$provider}-{$operation}-provider" => [$provider, $operation, false];
                }
            }
        }
    }

    #[DataProvider('strictProviderFailures')]
    public function test_strict_mode_keeps_provider_failures_out_of_exception_output(string $provider, string $operation, bool $throughService): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set("scrubber.secret_manager.providers.{$provider}.keys", $operation === 'key' ? ['failed-secret'] : ['*']);
        $responseBody = 'Remote response contained password=unloaded-secret-47c9';

        if ($provider === 'gitlab') {
            $this->createGitlabClientMock([new Response(500, [], $responseBody)]);
        } else {
            $clientClass = match ($provider) {
                'aws' => AwsSecretsManagerClient::class,
                'azure' => AzureKeyVaultClient::class,
                'google' => GoogleSecretManagerClient::class,
                'vault' => VaultClient::class,
            };
            $client = Mockery::mock($clientClass);
            $failure = $operation === 'key'
                ? new SecretProviderException('maximum nesting depth of 10: '.$responseBody, 0, new RuntimeException($responseBody))
                : new RuntimeException($responseBody);
            if ($operation === 'list') {
                $client->shouldReceive('listSecrets')->once()->andThrow($failure);
            } else {
                if ($operation === 'value') {
                    $metadata = match ($provider) {
                        'aws' => [['Name' => 'failed-secret']],
                        'vault' => ['failed-secret'],
                        default => [['name' => 'failed-secret']],
                    };
                    $client->shouldReceive('listSecrets')->once()->andReturn($metadata);
                } elseif ($operation === 'directory') {
                    $client->shouldReceive('listSecrets')->with('')->once()->andReturn(['failed-secret/']);
                    $client->shouldReceive('listSecrets')->with('failed-secret')->once()->andThrow($failure);
                }
                if ($operation === 'directory') {
                    // Incomplete discovery: never read back as a secret.
                    $client->shouldNotReceive('getSecret');
                } else {
                    $client->shouldReceive($provider === 'vault' ? 'getSecret' : 'getSecretValue')
                        ->with('failed-secret')->once()->andThrow($failure);
                }
            }
            $this->instance($clientClass, $client);
        }
        $providerClass = SecretService::$providers[$provider];

        try {
            if ($throughService) {
                SecretService::loadSecrets(collect([$providerClass]));
            } else {
                $providerClass::getAllSecrets();
            }
            $this->fail('Expected a SecretProviderException in strict mode.');
        } catch (SecretProviderException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringContainsString($provider, strtolower($e->getMessage()));
            if ($throughService) {
                // Rebuilt from safe metadata: provider name, subject, category.
                $this->assertMatchesRegularExpression("/^Scrubber: failed to \\w+ .+ from provider {$provider}: .+$/", $e->getMessage());
                $this->assertSame($provider, $e->getProvider());
                $this->assertTrue($e->isDescribed());
            }
            $this->assertStringNotContainsString('password=unloaded-secret-47c9', (string) $e);

            $record = $this->getTestLogRecord(new \DateTimeImmutable, 'Secret loading failed', ['exception' => $e]);
            $normalized = (new NormalizerFormatter)->format($record);
            $this->assertSame(SecretProviderException::class, $normalized['context']['exception']['class']);
            $this->assertStringNotContainsString('password=unloaded-secret-47c9', json_encode($normalized['context'], JSON_THROW_ON_ERROR));
        }
    }

    public function test_a_gitlab_transport_failure_names_the_exception_class(): void
    {
        // A full handler stack, so Guzzle's http_errors middleware turns the
        // 500 into the exception a real client raises.
        $this->instance(GitLabClient::class, new GitLabClient(new Client([
            'handler' => HandlerStack::create(new MockHandler([new Response(500, [], 'password=unloaded-secret-47c9')])),
        ])));

        try {
            Gitlab::getAllSecrets();
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            // The class is the one safe discriminator between a 401, a DNS
            // failure and a misconfigured client; the message and body stay out.
            $this->assertStringEndsWith(': '.ServerException::class.' (HTTP 500)', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('unloaded-secret-47c9', (string) $e);
        }
    }

    public function test_a_gitlab_response_that_is_not_json_is_reported_by_a_fixed_category(): void
    {
        $this->createGitlabClientMock([new Response(200, [], 'password=unloaded-secret-47c9')]);

        try {
            Gitlab::getAllSecrets();
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertSame('Scrubber: failed to retrieve secrets from provider gitlab: invalid JSON response', $e->getMessage());
            $this->assertStringNotContainsString('unloaded-secret-47c9', (string) $e);
        }
    }

    /**
     * A client's own SecretProviderException may carry anything in its
     * message; only a fixed category is reported, and nothing is kept.
     */
    public function test_a_gitlab_client_message_is_never_reported(): void
    {
        $client = Mockery::mock(GitLabClient::class);
        $client->shouldReceive('getPage')->andThrow(new SecretProviderException('client-message-sentinel-2c7e'));
        $client->shouldReceive('get')->andThrow(new SecretProviderException('client-message-sentinel-2c7e'));
        $this->instance(GitLabClient::class, $client);

        foreach ([fn () => Gitlab::getAllSecrets(), fn () => Gitlab::getSpecificSecret('KEY')] as $call) {
            try {
                $call();
                $this->fail('Expected a SecretProviderException.');
            } catch (SecretProviderException $e) {
                $this->assertSame('Scrubber: failed to retrieve secrets from provider gitlab: invalid JSON response', $e->getMessage());
                $this->assertSame('invalid JSON response', $e->getCategory());
                $this->assertStringNotContainsString('client-message-sentinel-2c7e', (string) $e);
            }
        }
    }

    public function test_fail_or_warn_throws_in_strict_mode_and_warns_otherwise(): void
    {
        $failure = SecretProviderException::failure('aws', 'unexpected response', SecretProviderException::secret('a'), 'retrieve');

        config()->set('scrubber.secret_manager.continue_on_failure', false);
        try {
            SecretService::failOrWarn($failure);
            $this->fail('Expected the failure to be thrown.');
        } catch (SecretProviderException $e) {
            $this->assertSame($failure, $e);
        }

        config()->set('scrubber.secret_manager.continue_on_failure', true);
        Log::shouldReceive('warning')->once()->with($failure->getMessage());
        SecretService::failOrWarn($failure);
    }

    public function test_fail_or_warn_takes_an_explicit_policy_over_the_config(): void
    {
        $failure = SecretProviderException::failure('vault', 'RuntimeException', SecretProviderException::directory('app/'), 'list');
        config()->set('scrubber.secret_manager.continue_on_failure', true);

        $this->expectExceptionObject($failure);

        SecretService::failOrWarn($failure, continueOnFailure: false);
    }

    public function test_continue_mode_keeps_other_providers(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        config()->set('scrubber.secret_manager.providers.vault.keys', ['*']);
        $this->createGitlabClientMock([new Response(500)]);

        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('listSecrets')->with('')->andReturn(['app']);
        $vault->shouldReceive('getSecret')->with('app')->andReturn(['token' => 'vault_token_value']);
        $this->instance(VaultClient::class, $vault);

        $secrets = SecretService::loadSecrets(collect([Gitlab::class, Vault::class]));

        $this->assertCount(1, $secrets);
        $this->assertSame('app.token', $secrets->first()->getKey());
    }

    public function test_a_warning_that_could_not_be_written_is_tried_again(): void
    {
        Log::shouldReceive('warning')->twice()->with('w')->andReturnUsing(function () {
            static $calls = 0;

            if ($calls++ === 0) {
                throw new RuntimeException('disk full');
            }
        });

        try {
            SecretService::warn('w');
            $this->fail('Expected the log failure.');
        } catch (RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());
        }

        SecretService::warn('w');
        SecretService::warn('w');
    }
}
