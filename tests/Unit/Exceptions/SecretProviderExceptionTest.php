<?php

namespace YorCreative\Scrubber\Tests\Unit\Exceptions;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use YorCreative\Scrubber\Exceptions\SecretDepthLimitException;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('Unit')]
class SecretProviderExceptionTest extends TestCase
{
    private const UPSTREAM = 'upstream-body-sentinel-5b6a';

    public function test_failure_builds_the_message_from_its_parts(): void
    {
        $e = SecretProviderException::failure('aws', RuntimeException::class, SecretProviderException::secret('db'), 'retrieve');

        $this->assertSame("Scrubber: failed to retrieve secret 'db' from provider aws: RuntimeException", $e->getMessage());
        $this->assertSame('aws', $e->getProvider());
        $this->assertSame("secret 'db'", $e->getSubject());
        $this->assertSame(RuntimeException::class, $e->getCategory());
        $this->assertTrue($e->isDescribed());
        $this->assertNull($e->getPrevious());
    }

    public function test_subjects(): void
    {
        $this->assertSame("secret 'a'", SecretProviderException::secret('a'));
        $this->assertSame("directory 'app/'", SecretProviderException::directory('app/'));
        $this->assertSame('entry 3', SecretProviderException::entry(3));
        $this->assertSame('row 7', SecretProviderException::row(7));
        $this->assertSame('Scrubber: failed to load secrets: '.RuntimeException::class, SecretProviderException::failure(null, RuntimeException::class)->getMessage());
    }

    public function test_names_lose_control_characters_and_invalid_bytes_and_are_capped(): void
    {
        $this->assertSame('a?b?c?d', SecretProviderException::safeName("a\nb\x1bc\u{202E}d"));
        $this->assertSame('a?b', SecretProviderException::safeName("a\xFFb"));

        $long = SecretProviderException::safeName(str_repeat('x', 500));
        $this->assertSame(SecretProviderException::MAX_NAME_LENGTH, mb_strlen($long));
        $this->assertStringEndsWith('...', $long);
        $this->assertSame($long, SecretProviderException::safeName($long), 'Cleaning twice changes nothing.');
    }

    public function test_an_undescribed_failure_is_reported_by_the_class_of_its_cause(): void
    {
        // A client's exception carries the upstream message and chain.
        $upstream = new SecretProviderException('Failed to get secret: '.self::UPSTREAM, 0, new RuntimeException(self::UPSTREAM));

        $e = SecretProviderException::fromThrowable('vault', $upstream, SecretProviderException::secret('app'), 'retrieve');

        $this->assertSame("Scrubber: failed to retrieve secret 'app' from provider vault: RuntimeException", $e->getMessage());
        $this->assertNull($e->getPrevious());
        $this->assertStringNotContainsString(self::UPSTREAM, (string) $e);
    }

    public function test_a_described_failure_keeps_its_own_metadata_and_gains_a_provider(): void
    {
        $inner = SecretProviderException::failure(null, 'not a Secret (int)', SecretProviderException::entry(2));

        $e = SecretProviderException::fromThrowable('stub', $inner, SecretProviderException::secret('ignored'));

        $this->assertNotSame($inner, $e);
        $this->assertSame('Scrubber: failed to load entry 2 from provider stub: not a Secret (int)', $e->getMessage());

        // A provider already named is not replaced.
        $this->assertSame('stub', SecretProviderException::fromThrowable('other', $e)->getProvider());
    }

    public function test_a_described_failure_without_a_subject_gains_the_callers(): void
    {
        // A failed page read is about no secret in particular; the caller
        // reading an explicit key knows which one it was after.
        $inner = SecretProviderException::failure('gitlab', 'unexpected response', null, 'retrieve');

        $e = SecretProviderException::fromThrowable('gitlab', $inner, SecretProviderException::secret("DB\nKEY"), 'retrieve');

        $this->assertSame("Scrubber: failed to retrieve secret 'DB?KEY' from provider gitlab: unexpected response", $e->getMessage());
        $this->assertSame("secret 'DB?KEY'", $e->getSubject());

        // Without a subject from the caller either, it stays about the provider.
        $this->assertNull(SecretProviderException::fromThrowable('gitlab', $inner)->getSubject());
    }

    public function test_metadata_holds_scalars_only_and_rebuilds_the_diagnostic(): void
    {
        $depth = new SecretDepthLimitException('bundle', 10);

        $metadata = $depth->toMetadata();
        array_walk_recursive($metadata, fn ($value) => $this->assertTrue($value === null || is_scalar($value)));

        $rebuilt = SecretProviderException::fromMetadata($metadata, 'gitlab');
        $this->assertInstanceOf(SecretDepthLimitException::class, $rebuilt);
        $this->assertSame("Scrubber: secret 'bundle' from provider gitlab exceeds the maximum nesting depth of 10; deeper values were not loaded", $rebuilt->getMessage());
        $this->assertSame('nesting depth limit', $rebuilt->getCategory());

        $directory = new SecretDepthLimitException("app\n/", 10, directory: true, provider: 'vault');
        $this->assertSame("Scrubber: Vault path 'app?/' from provider vault exceeds the maximum directory depth of 10; secrets below it were not loaded", $directory->getMessage());
        $this->assertSame("directory 'app?/'", $directory->getSubject());
    }

    public function test_a_failed_http_request_is_reported_with_its_status(): void
    {
        $request = new Request('GET', 'http://vault/'.self::UPSTREAM);
        $denied = new ClientException(self::UPSTREAM, $request, new Response(403, [], self::UPSTREAM));
        $refused = new ConnectException(self::UPSTREAM, $request);

        $category = fn (\Throwable $cause) => SecretProviderException::fromThrowable('vault', new SecretProviderException(self::UPSTREAM, 0, $cause))->getCategory();

        $this->assertSame('GuzzleHttp\Exception\ClientException (HTTP 403)', $category($denied));
        $this->assertSame('GuzzleHttp\Exception\ConnectException', $category($refused));
        $this->assertSame('GuzzleHttp\Exception\ClientException (HTTP 403)', SecretProviderException::fromThrowable('gitlab', $denied)->getCategory());
    }

    public function test_a_failure_without_a_cause_or_a_category_is_reported_by_its_class(): void
    {
        $this->assertSame(SecretProviderException::class, SecretProviderException::fromThrowable('vault', new SecretProviderException(self::UPSTREAM))->getCategory());
    }
}
