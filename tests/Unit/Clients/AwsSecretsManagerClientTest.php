<?php

namespace YorCreative\Scrubber\Tests\Unit\Clients;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Providers\AwsSecretsManager;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * The AWS SDK is not a dependency of this package, so the client is exercised
 * against a stand-in for the SDK client. Like the real one, it returns blob
 * members already base64-decoded (JsonParser decodes them while parsing the
 * response); whether that matches the real SDK is a live check.
 */
#[Group('AwsSecretsManagerClient')]
#[Group('Unit')]
class AwsSecretsManagerClientTest extends TestCase
{
    protected function sdkReturning(array $result): object
    {
        return new class($result)
        {
            public function __construct(private array $result) {}

            public function getSecretValue(array $params): object
            {
                $result = $this->result;

                return new class($result)
                {
                    public function __construct(private array $data) {}

                    public function get(string $key): mixed
                    {
                        return $this->data[$key] ?? null;
                    }
                };
            }
        };
    }

    public function test_secret_string_is_returned_as_is(): void
    {
        $client = new AwsSecretsManagerClient($this->sdkReturning(['Name' => 'app', 'SecretString' => 'c2VjcmV0']));

        $this->assertSame(['name' => 'app', 'value' => 'c2VjcmV0'], $client->getSecretValue('app'));
    }

    public function test_secret_binary_is_used_as_the_sdk_returned_it(): void
    {
        $opaque = "\x00\xff\xfeopaque-bytes\x80";
        $client = new AwsSecretsManagerClient($this->sdkReturning(['Name' => 'app', 'SecretBinary' => $opaque]));

        $this->assertSame($opaque, $client->getSecretValue('app')['value']);
    }

    public function test_secret_binary_that_looks_like_base64_is_not_decoded_again(): void
    {
        $looksEncoded = 'c2VjcmV0LXZhbHVl';
        $client = new AwsSecretsManagerClient($this->sdkReturning(['Name' => 'app', 'SecretBinary' => $looksEncoded]));

        $this->assertSame($looksEncoded, $client->getSecretValue('app')['value']);
    }

    public function test_a_missing_value_is_null_so_the_provider_reports_it(): void
    {
        $client = new AwsSecretsManagerClient($this->sdkReturning(['Name' => 'app']));

        $this->assertNull($client->getSecretValue('app')['value']);
    }

    public static function binarySecrets(): array
    {
        return [
            'opaque bytes' => ["\x00\xff\xfe-opaque-bytes-\x80"],
            'bytes that look like base64' => ['c2VjcmV0LXZhbHVl'],
        ];
    }

    #[DataProvider('binarySecrets')]
    public function test_a_binary_secret_is_selected_and_redacted_by_its_exact_bytes(string $bytes): void
    {
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set('scrubber.secret_manager.providers.aws.enabled', true);
        config()->set('scrubber.secret_manager.providers.aws.keys', ['app']);
        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        $this->instance(
            AwsSecretsManagerClient::class,
            new AwsSecretsManagerClient($this->sdkReturning(['Name' => 'app', 'SecretBinary' => $bytes]))
        );
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);

        $this->assertSame($bytes, Secret::decrypt(AwsSecretsManager::getSpecificSecret('app')->getVariable()));
        $this->assertSame(
            'x='.config('scrubber.redaction'),
            Scrubber::processMessage('x='.$bytes)
        );
    }
}
