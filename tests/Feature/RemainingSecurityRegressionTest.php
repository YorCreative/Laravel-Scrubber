<?php

namespace YorCreative\Scrubber\Tests\Feature;

use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Clients\VaultClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\TestCase;

class RemainingSecurityRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.enabled', true);
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);
    }

    public function test_large_json_secret_does_not_disable_all_log_content(): void
    {
        config()->set('scrubber.secret_manager.providers.aws.enabled', true);
        $data = [];
        for ($i = 0; $i < 100; $i++) {
            $data['field_'.$i] = str_repeat('x', 400).'-'.$i;
        }
        $raw = json_encode($data);
        $client = Mockery::mock(AwsSecretsManagerClient::class);
        $client->shouldReceive('listSecrets')->once()->andReturn([['Name' => 'bundle']]);
        $client->shouldReceive('getSecretValue')->with('bundle')->once()
            ->andReturn(['name' => 'bundle', 'value' => $raw]);
        $this->instance(AwsSecretsManagerClient::class, $client);
        $this->assertLessThan(65536, strlen($raw));
        $this->assertSame('ordinary log line', Scrubber::processMessage('ordinary log line'));
        $this->assertSame(config('scrubber.redaction'), Scrubber::processMessage($raw));
        $this->artisan('scrubber:validate')
            ->expectsOutputToContain('101 passed, 0 failed')
            ->assertExitCode(0);
    }

    public function test_continue_mode_honors_current_policy_during_previous_strict_backoff(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', true);
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->createGitlabClientMock([
            new Response(500),
            new Response(200, [], json_encode([['key' => 'TOKEN', 'value' => 'token-recovered-44']])),
        ]);
        try {
            app(RegexRepository::class);
            $this->fail('Expected strict failure.');
        } catch (SecretProviderException) {
        }
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        $this->assertSame('hello', Scrubber::processMessage('hello'));
    }

    public function test_held_warning_survives_an_intermediate_log_with_context(): void
    {
        config()->set('scrubber.secret_manager.providers.vault.enabled', true);
        config()->set('scrubber.secret_manager.providers.vault.keys', ['unavailable', 'app']);
        $vault = Mockery::mock(VaultClient::class);
        $vault->shouldReceive('getSecret')->with('unavailable')->once()->andThrow(new RuntimeException('password=unloaded-secret-47c9'));
        $vault->shouldReceive('getSecret')->with('app')->once()->andReturnUsing(function () {
            Log::info('fetching app', ['request' => 'provider-request']);

            return ['token' => 'vault-secret-dd44'];
        });
        $this->instance(VaultClient::class, $vault);
        $handler = $this->scrubbedLogChannel();
        Log::info('hello');
        $warnings = array_values(array_filter($handler->getRecords(), fn ($r) => $r->level->value === 300));
        $this->assertCount(1, $warnings);
        $this->assertSame("Scrubber: failed to retrieve secret 'unavailable' from provider vault: RuntimeException", $warnings[0]->message);
        $this->assertStringNotContainsString('unloaded-secret-47c9', $warnings[0]->message);
    }
}
