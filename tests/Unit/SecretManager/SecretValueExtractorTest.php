<?php

namespace YorCreative\Scrubber\Tests\Unit\SecretManager;

use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Clients\AwsSecretsManagerClient;
use YorCreative\Scrubber\Exceptions\SecretDepthLimitException;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretValueExtractor;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('SecretManager')]
#[Group('Unit')]
class SecretValueExtractorTest extends TestCase
{
    public function test_it_flattens_every_leaf_of_a_json_value(): void
    {
        $raw = '{"username":"u","password":"p@ss","port":5432,"tls":true,"opts":{"key":"k"}}';
        $secrets = SecretValueExtractor::fromValue('db', $raw);

        $this->assertSame(
            ['db.username', 'db.password', 'db.port', 'db.opts.key', 'db'],
            $secrets->map(fn (Secret $s) => $s->getKey())->all()
        );
        $this->assertSame('p@ss', Secret::decrypt($secrets[1]->getVariable()));
        $this->assertSame($raw, Secret::decrypt($secrets->last()->getVariable()));
    }

    public static function leaflessNonEmptyDocuments(): array
    {
        return [
            'boolean only' => ['{"enabled":true}'],
            'null only' => ['{"a":null}'],
            'nested empty object' => ['{"a":{}}'],
            'array of booleans' => ['[true,false]'],
            'empty string leaf' => ['{"a":""}'],
        ];
    }

    #[DataProvider('leaflessNonEmptyDocuments')]
    public function test_a_non_empty_document_without_leaves_is_kept_whole(string $raw): void
    {
        $secrets = SecretValueExtractor::fromValue('config', $raw);

        $this->assertSame(['config'], $secrets->map(fn (Secret $s) => $s->getKey())->all());
        $this->assertSame($raw, Secret::decrypt($secrets->first()->getVariable()));
    }

    public static function emptyContainers(): array
    {
        return [
            'empty object' => ['{}'],
            'empty array' => ['[]'],
            'padded empty object' => [" \n\t{ \r\n}\n "],
            'padded empty array' => ["\t[ \n ]  "],
        ];
    }

    #[DataProvider('emptyContainers')]
    public function test_an_empty_container_loads_nothing_whatever_the_min_length(string $raw): void
    {
        $this->assertCount(0, SecretValueExtractor::fromValue('config', $raw));

        config()->set('scrubber.secret_manager.min_length', 0);
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);

        $this->assertCount(0, SecretValueExtractor::fromValue('config', $raw));
    }

    public function test_the_document_keeps_its_escaped_original_bytes_beside_the_leaves(): void
    {
        $raw = '{"password":"p\u00e4ss\/word","tls":true}';
        $secrets = SecretValueExtractor::fromValue('db', $raw);

        $this->assertSame(['db.password', 'db'], $secrets->map(fn (Secret $s) => $s->getKey())->all());
        $this->assertSame("p\u{e4}ss/word", Secret::decrypt($secrets->first()->getVariable()));
        $this->assertSame($raw, Secret::decrypt($secrets->last()->getVariable()));
    }

    public function test_duplicate_names_in_a_document_keep_the_last_value_and_the_original(): void
    {
        $raw = '{"token":"first-value-1111","token":"last-value-2222"}';
        $secrets = SecretValueExtractor::fromValue('db', $raw);

        $this->assertSame(['db.token', 'db'], $secrets->map(fn (Secret $s) => $s->getKey())->all());
        $this->assertSame('last-value-2222', Secret::decrypt($secrets->first()->getVariable()));
        $this->assertSame($raw, Secret::decrypt($secrets->last()->getVariable()));
    }

    private const BIG_INT = '12345678901234567890123';

    public function test_a_large_integer_leaf_keeps_its_exact_digits(): void
    {
        $secrets = SecretValueExtractor::fromValue('db', '{"id":'.self::BIG_INT.'}');

        $this->assertSame('db.id', $secrets->first()->getKey());
        $this->assertSame(self::BIG_INT, Secret::decrypt($secrets->first()->getVariable()));
    }

    public function test_logging_the_exact_digits_of_a_large_integer_leaf_is_redacted(): void
    {
        config()->set('scrubber.regex_loader', []);
        config()->set('scrubber.config_loader', []);
        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', false);
        config()->set('scrubber.secret_manager.providers.aws.enabled', true);
        config()->set('scrubber.secret_manager.providers.aws.keys', ['big']);
        $this->instance(AwsSecretsManagerClient::class, $this->awsReturning('{"id":'.self::BIG_INT.'}'));
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);

        $this->assertSame(
            'id='.config('scrubber.redaction'),
            Scrubber::processMessage('id='.self::BIG_INT)
        );
    }

    private function awsReturning(string $value): AwsSecretsManagerClient
    {
        $client = Mockery::mock(AwsSecretsManagerClient::class);
        $client->shouldReceive('getSecretValue')->andReturn(['name' => 'big', 'value' => $value]);

        return $client;
    }

    public function test_a_plain_value_is_a_single_secret(): void
    {
        $secrets = SecretValueExtractor::fromValue('x', 'plain');

        $this->assertCount(1, $secrets);
        $this->assertSame('x', $secrets->first()->getKey());
        $this->assertSame('plain', Secret::decrypt($secrets->first()->getVariable()));
    }

    public function test_an_empty_value_yields_nothing(): void
    {
        $this->assertCount(0, SecretValueExtractor::fromValue('x', ''));
    }

    public function test_a_raw_zero_is_a_single_secret(): void
    {
        $secrets = SecretValueExtractor::fromValue('x', '0');

        $this->assertCount(1, $secrets);
        $this->assertSame('0', Secret::decrypt($secrets->first()->getVariable()));
    }

    public function test_a_structured_zero_is_a_secret(): void
    {
        $secrets = SecretValueExtractor::fromValue('x', '{"pin":"0"}');

        $this->assertSame(['x.pin', 'x'], $secrets->map(fn (Secret $s) => $s->getKey())->all());
        $this->assertSame('0', Secret::decrypt($secrets->first()->getVariable()));
    }

    /**
     * A secret whose deepest leaf sits one level past MAX_DEPTH, beside a
     * shallow leaf that is well within it.
     */
    private function tooDeep(): array
    {
        $deep = ['leaf' => 'deep-value-8888'];

        for ($i = 0; $i < SecretValueExtractor::MAX_DEPTH; $i++) {
            $deep = ['n' => $deep];
        }

        return ['shallow' => 'keep-me-7777', 'deep' => $deep];
    }

    public function test_depth_limit_in_continue_mode_keeps_shallow_leaves_and_warns(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        Log::spy();

        $secrets = SecretValueExtractor::fromData('root', $this->tooDeep());

        $this->assertSame(['root.shallow'], $secrets->map(fn (Secret $s) => $s->getKey())->all());

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message) => str_contains($message, 'exceeds the maximum nesting depth')
                // The secret's name, not the field names below it.
                && str_contains($message, "secret 'root'")
                && ! str_contains($message, 'root.deep')
                && ! str_contains($message, 'deep-value-8888')
                && ! str_contains($message, 'keep-me-7777')
        )->once();
    }

    public function test_depth_limit_in_strict_mode_throws(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);

        try {
            SecretValueExtractor::fromData('root', $this->tooDeep());
            $this->fail('Expected a SecretProviderException in strict mode.');
        } catch (SecretProviderException $e) {
            $this->assertStringContainsString("secret 'root'", $e->getMessage());
            $this->assertStringNotContainsString('root.deep', $e->getMessage());
            $this->assertSame('root', $e->path);
            $this->assertStringNotContainsString('deep-value-8888', $e->getMessage());
            $this->assertStringNotContainsString('keep-me-7777', $e->getMessage());
        }
    }

    public function test_depth_limit_in_continue_mode_keeps_the_raw_value_when_every_leaf_is_too_deep(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        Log::spy();
        $document = $this->tooDeep();
        unset($document['shallow']);
        $raw = json_encode($document);

        $secrets = SecretValueExtractor::fromValue('root', $raw);

        $this->assertSame(['root'], $secrets->map(fn (Secret $s) => $s->getKey())->all());
        $this->assertSame($raw, Secret::decrypt($secrets->first()->getVariable()));
        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message) => str_contains($message, "secret 'root'") && ! str_contains($message, 'root.deep') && ! str_contains($message, 'deep-value-8888')
        )->once();
    }

    private function beyondJsonDecoderDepth(): string
    {
        return str_repeat('{"nested":', 512).'{"password":"deep-value-8888"}'.str_repeat('}', 512);
    }

    public function test_json_decoder_depth_limit_in_strict_mode_throws(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $raw = $this->beyondJsonDecoderDepth();
        $this->assertIsArray(json_decode($raw, true, 1024, JSON_THROW_ON_ERROR));

        try {
            SecretValueExtractor::fromValue('root', $raw);
            $this->fail('Expected a depth-limit failure instead of accepting only the raw secret.');
        } catch (SecretDepthLimitException $e) {
            $this->assertSame('root', $e->path);
            // The limit that fired is the decoder's, not the extractor's.
            $this->assertSame(SecretValueExtractor::DECODER_MAX_DEPTH, $e->maxDepth);
            $this->assertStringContainsString('could not be decoded', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('deep-value-8888', $e->getMessage());
        }
    }

    public function test_json_decoder_depth_limit_in_continue_mode_warns_and_keeps_the_raw_value(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', true);
        Log::spy();
        $raw = $this->beyondJsonDecoderDepth();

        $secrets = SecretValueExtractor::fromValue('root', $raw);

        $this->assertCount(1, $secrets);
        $this->assertSame('root', $secrets->first()->getKey());
        $this->assertSame($raw, Secret::decrypt($secrets->first()->getVariable()));
        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message) => str_contains($message, 'maximum nesting depth of '.SecretValueExtractor::DECODER_MAX_DEPTH)
                && str_contains($message, 'could not be decoded')
                && str_contains($message, 'root')
                && ! str_contains($message, 'deep-value-8888')
        )->once();
    }
}
