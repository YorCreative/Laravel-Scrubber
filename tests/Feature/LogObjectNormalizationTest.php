<?php

namespace YorCreative\Scrubber\Tests\Feature;

use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Uri as Psr7Uri;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Uri as LaravelUri;
use League\Uri\Uri as LeagueUri;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Response;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Support\LogRecordFactory;
use YorCreative\Scrubber\Tests\Fixtures\ObjectExtraProcessor;
use YorCreative\Scrubber\Tests\Fixtures\SecretiveDto;
use YorCreative\Scrubber\Tests\Fixtures\StringableThing;
use YorCreative\Scrubber\Tests\Fixtures\ThrowingSerializer;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Issue #28: objects in context and extra reached the formatter either as an
 * empty array (exceptions: json_encode() of a Throwable is "{}") or as live
 * objects the formatter renders after the scrubber has run. They are now
 * normalized the way Monolog's NormalizerFormatter would, and scrubbed.
 */
#[Group('ScrubLog')]
#[Group('Feature')]
class LogObjectNormalizationTest extends TestCase
{
    private const SECRET = 'sk_live_EXAMPLENOTAREAL01';

    protected function tearDown(): void
    {
        ObjectExtraProcessor::$extra = [];

        parent::tearDown();
    }

    public static function fields(): array
    {
        return ['context' => ['context'], 'extra' => ['extra']];
    }

    public function test_an_exception_in_context_is_no_longer_logged_as_an_empty_array(): void
    {
        $handler = $this->scrubbedLogChannel();
        $handler->setFormatter(new LineFormatter('%message% %context%'));

        Log::error('boom', ['exception' => new \RuntimeException('failed with '.self::SECRET)]);

        $formatted = $handler->getRecords()[0]->formatted;

        $this->assertStringNotContainsString('{"exception":[]}', $formatted);
        $this->assertStringContainsString('"class":"RuntimeException"', $formatted);
        $this->assertStringContainsString('"message":"failed with **redacted**"', $formatted);
        $this->assertStringNotContainsString(self::SECRET, $formatted);
    }

    #[DataProvider('fields')]
    public function test_objects_are_normalized_and_scrubbed_with_a_real_formatter(string $field): void
    {
        $previous = new \LogicException('previous '.self::SECRET, 7);
        $line = __LINE__ + 1;
        $exception = new class('outer '.self::SECRET, 42, $previous) extends \RuntimeException
        {
            private string $apiToken = 'private-exception-state';
        };

        $objects = [
            'exception' => $exception,
            'when' => new \DateTimeImmutable('2022-08-15T22:12:32+02:00'),
            'stringable' => new StringableThing,
            'dto' => new SecretiveDto(self::SECRET, 'private-password'),
            'broken' => new ThrowingSerializer,
            'kept' => 5,
        ];

        $handler = $this->scrubbedLogChannel(processors: [ObjectExtraProcessor::class]);
        $handler->setFormatter(new JsonFormatter);

        if ($field === 'extra') {
            ObjectExtraProcessor::$extra = $objects;
            Log::error('boom');
        } else {
            Log::error('boom', $objects);
        }

        $formatted = $handler->getRecords()[0]->formatted;
        $logged = json_decode($formatted, true)[$field];

        $this->assertStringNotContainsString(self::SECRET, $formatted);
        $this->assertStringNotContainsString('private-exception-state', $formatted);
        $this->assertStringNotContainsString('private-password', $formatted);
        $this->assertStringNotContainsString('hidden-value', $formatted);

        $e = $logged['exception'];
        $this->assertSame('RuntimeException@anonymous', $e['class']);
        $this->assertSame('outer **redacted**', $e['message']);
        $this->assertSame(42, $e['code']);
        $this->assertSame(__FILE__.':'.$line, $e['file']);
        $this->assertNotEmpty($e['trace']);
        foreach ($e['trace'] as $frame) {
            $this->assertMatchesRegularExpression('/^[^()]+:\d+$/', $frame);
        }
        $this->assertSame('LogicException', $e['previous']['class']);
        $this->assertSame('previous **redacted**', $e['previous']['message']);
        $this->assertSame(7, $e['previous']['code']);
        $this->assertSame(__FILE__.':'.($line - 2), $e['previous']['file']);

        $this->assertSame('2022-08-15T22:12:32+02:00', $logged['when']);
        $this->assertSame('stringified', $logged['stringable']);
        $this->assertSame(['name' => '**redacted**'], $logged['dto']);
        $this->assertSame('[unserializable '.ThrowingSerializer::class.']', $logged['broken']);
        $this->assertSame(5, $logged['kept']);
    }

    #[DataProvider('fields')]
    public function test_no_live_object_reaches_the_handler(string $field): void
    {
        $objects = [
            'exception' => new \RuntimeException('x', 0, new \LogicException('y')),
            'when' => new \DateTimeImmutable,
            'stringable' => new StringableThing,
            'dto' => new SecretiveDto('a', 'b'),
        ];

        $handler = $this->scrubbedLogChannel(processors: [ObjectExtraProcessor::class]);

        if ($field === 'extra') {
            ObjectExtraProcessor::$extra = $objects;
            Log::error('boom');
        } else {
            Log::error('boom', $objects);
        }

        $values = $handler->getRecords()[0]->{$field};
        array_walk_recursive($values, function ($value) {
            $this->assertIsNotObject($value);
        });
    }

    #[DataProvider('fields')]
    public function test_a_self_referencing_array_is_logged(string $field): void
    {
        $values = ['token' => self::SECRET];
        $values['self'] = &$values;

        $logged = json_decode($this->logWithJsonFormatter($field, $values), true)[$field];

        $this->assertSame('**redacted**', $logged['token']);

        // Merging into extra may copy the outer array, which moves the cut
        // one level down; either way the cycle ends in the marker.
        $branch = $logged['self'];
        for ($i = 0; $i < 3 && is_array($branch); $i++) {
            $this->assertSame('**redacted**', $branch['token']);
            $branch = $branch['self'];
        }
        $this->assertSame('[recursion]', $branch);
    }

    #[DataProvider('fields')]
    public function test_http_messages_are_logged_by_class_only(string $field): void
    {
        $formatted = $this->logWithJsonFormatter($field, self::httpMessages());
        $logged = json_decode($formatted, true)[$field];

        $this->assertStringNotContainsString('sentinel', $formatted);
        $this->assertSame('[object Illuminate\Http\Request]', $logged['request']);
        $this->assertSame('[object Symfony\Component\HttpFoundation\Response]', $logged['response']);
        $this->assertSame('[object GuzzleHttp\Psr7\Request]', $logged['psr_request']);
        $this->assertSame('[object GuzzleHttp\Psr7\Response]', $logged['psr_response']);
        $this->assertSame('[object Illuminate\Http\Client\Request]', $logged['client_request']);
        $this->assertSame('[object Illuminate\Http\Client\Response]', $logged['client_response']);
        $this->assertHttpPartsAreOpaque($logged);
    }

    public function test_http_messages_in_a_direct_array_are_logged_by_class_only(): void
    {
        $scrubbed = Scrubber::processMessage(self::httpMessages());

        $formatted = (new LineFormatter('%context%'))->format(LogRecordFactory::buildRecord(
            new \DateTimeImmutable, 'testing', Level::Info->value, 'message', $scrubbed, []
        ));

        $this->assertStringNotContainsString('sentinel', $formatted);
        $this->assertSame('[object Illuminate\Http\Request]', $scrubbed['request']);
        $this->assertSame('[object Illuminate\Http\Client\Request]', $scrubbed['client_request']);
        $this->assertSame('[object Illuminate\Http\Client\Response]', $scrubbed['client_response']);
        $this->assertHttpPartsAreOpaque($scrubbed);
    }

    #[DataProvider('fields')]
    public function test_logging_a_non_seekable_stream_does_not_consume_it(string $field): void
    {
        $stream = new NoSeekStream(Utils::streamFor('unread-stream-payload'));

        $formatted = $this->logWithJsonFormatter($field, ['body' => $stream]);

        $this->assertSame('unread-stream-payload', $stream->getContents());
        $this->assertStringNotContainsString('unread-stream-payload', $formatted);
    }

    public function test_a_non_seekable_stream_in_a_direct_array_is_not_consumed(): void
    {
        $stream = new NoSeekStream(Utils::streamFor('unread-stream-payload'));

        $scrubbed = Scrubber::processMessage(['body' => $stream]);

        $this->assertSame('unread-stream-payload', $stream->getContents());
        $this->assertSame('[object GuzzleHttp\Psr7\NoSeekStream]', $scrubbed['body']);
    }

    /**
     * The parts of an HTTP message render the same data as the message: a
     * HeaderBag and a Cookie through __toString(), a PSR-7 stream its whole
     * body, a PSR-7 URI its userinfo. A ServerBag is not Stringable and has no
     * public properties, so it is logged as an empty array, as in v3.10.
     */
    private function assertHttpPartsAreOpaque(array $logged): void
    {
        $this->assertSame('[object Symfony\Component\HttpFoundation\HeaderBag]', $logged['header_bag']);
        $this->assertSame('[object Symfony\Component\HttpFoundation\HeaderBag]', $logged['request_headers']);
        $this->assertSame('[object Symfony\Component\HttpFoundation\ResponseHeaderBag]', $logged['response_headers']);
        $this->assertSame('[object Symfony\Component\HttpFoundation\Cookie]', $logged['cookie']);
        $this->assertSame('[object GuzzleHttp\Psr7\Stream]', $logged['stream']);
        $this->assertSame('[object GuzzleHttp\Psr7\Uri]', $logged['uri']);
        $this->assertSame('[object League\Uri\Uri]', $logged['league_uri']);
        $this->assertSame('[object Illuminate\Support\Uri]', $logged['laravel_uri']);
        $this->assertSame('[object Illuminate\Support\UriQueryString]', $logged['laravel_query']);
        $this->assertSame([], $logged['server_bag']);
    }

    /**
     * Symfony's Request and Response render every header, cookie and the body
     * through __toString(); PSR-7 messages carry the same data, and Laravel's
     * HTTP client Response renders its body through __toString() too. A
     * sentinel marks each part that must not reach the log.
     */
    private static function httpMessages(): array
    {
        return [
            'request' => Request::create(
                '/login?q=query-sentinel',
                'POST',
                ['field' => 'param-sentinel'],
                ['laravel_session' => 'cookie-sentinel'],
                [],
                ['HTTP_AUTHORIZATION' => 'auth-sentinel'],
                'body-sentinel'
            ),
            'response' => new Response('response-body-sentinel', 200, ['X-Token' => 'response-header-sentinel']),
            'psr_request' => new Psr7Request('POST', 'https://example.test', ['Authorization' => 'psr-auth-sentinel'], 'psr-body-sentinel'),
            'psr_response' => new Psr7Response(200, ['X-Token' => 'psr-header-sentinel'], 'psr-response-sentinel'),
            'client_request' => new ClientRequest(
                new Psr7Request('POST', 'https://api.example.test', ['Authorization' => 'client-auth-sentinel'], 'client-body-sentinel')
            ),
            'client_response' => new ClientResponse(
                new Psr7Response(200, ['X-Token' => 'client-header-sentinel'], '{"access_token":"tok-sentinel"}')
            ),
            'header_bag' => new HeaderBag([
                'Authorization' => 'headerbag-auth-sentinel',
                'Cookie' => 'laravel_session=headerbag-cookie-sentinel',
            ]),
            'request_headers' => self::sentinelRequest()->headers,
            'server_bag' => self::sentinelRequest()->server,
            'response_headers' => self::sentinelResponse()->headers,
            'cookie' => new Cookie('s', 'cookie-object-sentinel'),
            'stream' => Utils::streamFor('{"access_token":"stream-body-sentinel"}'),
            'uri' => new Psr7Uri('https://user:uri-password-sentinel@example.test/?q=uri-query-sentinel'),
            'league_uri' => LeagueUri::new('https://user:league-password-sentinel@example.test/?q=league-query-sentinel'),
            'laravel_uri' => LaravelUri::of('https://user:laravel-password-sentinel@example.test/?q=laravel-query-sentinel'),
            'laravel_query' => LaravelUri::of('https://example.test/?q=laravel-bag-sentinel')->query(),
        ];
    }

    private static function sentinelRequest(): Request
    {
        return Request::create(
            '/login',
            'POST',
            [],
            ['laravel_session' => 'request-cookie-sentinel'],
            [],
            ['HTTP_AUTHORIZATION' => 'request-auth-sentinel', 'HTTP_COOKIE' => 'laravel_session=request-cookie-header-sentinel']
        );
    }

    private static function sentinelResponse(): Response
    {
        $response = new Response('', 200, ['X-Token' => 'response-headerbag-sentinel']);
        $response->headers->setCookie(new Cookie('s', 'response-cookie-sentinel'));

        return $response;
    }

    private function logWithJsonFormatter(string $field, array $values): string
    {
        $handler = $this->scrubbedLogChannel(processors: [ObjectExtraProcessor::class]);
        $handler->setFormatter(new JsonFormatter);

        if ($field === 'extra') {
            ObjectExtraProcessor::$extra = $values;
            Log::error('boom');
        } else {
            Log::error('boom', $values);
        }

        return $handler->getRecords()[0]->formatted;
    }
}
