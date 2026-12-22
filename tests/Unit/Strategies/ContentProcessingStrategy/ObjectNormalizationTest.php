<?php

namespace YorCreative\Scrubber\Tests\Unit\Strategies\ContentProcessingStrategy;

use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use PHPUnit\Framework\Attributes\Group;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\Tests\Fixtures\BackedStatus;
use YorCreative\Scrubber\Tests\Fixtures\MixedVisibility;
use YorCreative\Scrubber\Tests\Fixtures\PureStatus;
use YorCreative\Scrubber\Tests\Fixtures\SecretiveDto;
use YorCreative\Scrubber\Tests\Fixtures\StringableThing;
use YorCreative\Scrubber\Tests\TestCase;

/**
 * Objects in arrays passed straight to Scrubber::processMessage() are
 * normalized the way Monolog's NormalizerFormatter normalizes them, then
 * every string in the result is scrubbed. (Context and extra go through the
 * same code; see the ObjectNormalization feature test.)
 */
#[Group('ContentProcessingStrategy')]
#[Group('Unit')]
class ObjectNormalizationTest extends TestCase
{
    private const SECRET = 'sk_live_EXAMPLENOTAREAL01';

    public function test_an_exception_becomes_its_monolog_shape_with_its_previous_one(): void
    {
        $previous = new \LogicException('inner '.self::SECRET, 7);
        $line = __LINE__ + 1;
        $exception = new \RuntimeException('outer '.self::SECRET, 42, $previous);

        $scrubbed = Scrubber::processMessage(['exception' => $exception]);
        $shape = $scrubbed['exception'];

        $this->assertSame(
            ['class', 'message', 'code', 'file', 'trace', 'previous'],
            array_keys($shape)
        );
        $this->assertSame('RuntimeException', $shape['class']);
        $this->assertSame('outer **redacted**', $shape['message']);
        $this->assertSame(42, $shape['code']);
        $this->assertSame(__FILE__.':'.$line, $shape['file']);
        $this->assertNotEmpty($shape['trace']);
        foreach ($shape['trace'] as $frame) {
            $this->assertMatchesRegularExpression('/^[^()]+:\d+$/', $frame, 'A trace entry is file:line only.');
        }

        $this->assertSame('LogicException', $shape['previous']['class']);
        $this->assertSame('inner **redacted**', $shape['previous']['message']);
        $this->assertSame(7, $shape['previous']['code']);
        $this->assertSame(__FILE__.':'.($line - 2), $shape['previous']['file']);
        $this->assertArrayNotHasKey('previous', $shape['previous']);
    }

    public function test_an_exception_keeps_its_private_state_private(): void
    {
        $exception = new class('message') extends \RuntimeException
        {
            private string $apiToken = 'private-exception-state';

            public string $publicNote = 'public-exception-state';
        };

        $scrubbed = Scrubber::processMessage(['e' => $exception]);

        $this->assertSame('RuntimeException@anonymous', $scrubbed['e']['class']);
        $dump = var_export($scrubbed, true);
        $this->assertStringNotContainsString('private-exception-state', $dump);
        $this->assertStringNotContainsString('public-exception-state', $dump);
    }

    public function test_a_json_serializable_exception_uses_its_serializer(): void
    {
        $exception = new class('message') extends \RuntimeException implements \JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                return ['reason' => 'declined', 'token' => 'sk_live_EXAMPLENOTAREAL01'];
            }
        };

        $scrubbed = Scrubber::processMessage(['e' => $exception]);

        $this->assertSame(['reason' => 'declined', 'token' => '**redacted**'], $scrubbed['e']);
    }

    public function test_a_date_becomes_a_formatted_string(): void
    {
        $scrubbed = Scrubber::processMessage([
            'immutable' => new \DateTimeImmutable('2022-08-15T22:12:32.502986+02:00'),
            'mutable' => new \DateTime('2022-08-15T22:12:32+00:00'),
        ]);

        $this->assertSame('2022-08-15T22:12:32+02:00', $scrubbed['immutable']);
        $this->assertSame('2022-08-15T22:12:32+00:00', $scrubbed['mutable']);
    }

    public function test_a_stringable_becomes_its_string(): void
    {
        $scrubbed = Scrubber::processMessage([
            'thing' => new StringableThing,
            'secret' => new class
            {
                public function __toString(): string
                {
                    return 'token sk_live_EXAMPLENOTAREAL01';
                }
            },
        ]);

        $this->assertSame('stringified', $scrubbed['thing']);
        $this->assertSame('token **redacted**', $scrubbed['secret']);
    }

    public function test_a_json_serializable_becomes_its_serialized_data_scrubbed(): void
    {
        $scrubbed = Scrubber::processMessage([
            'dto' => new SecretiveDto('sk_live_EXAMPLENOTAREAL01', 'private-password'),
            'scalar' => new class implements \JsonSerializable
            {
                public function jsonSerialize(): mixed
                {
                    return 42;
                }
            },
        ]);

        $this->assertSame(['name' => '**redacted**'], $scrubbed['dto']);
        $this->assertSame(42, $scrubbed['scalar']);
        $this->assertStringNotContainsString('private-password', var_export($scrubbed, true));
    }

    public function test_other_objects_become_their_public_properties(): void
    {
        $scrubbed = Scrubber::processMessage(['obj' => new MixedVisibility]);

        $this->assertSame(['pub' => 'public-value'], $scrubbed['obj']);
    }

    public function test_objects_nested_inside_normalized_objects_are_normalized_too(): void
    {
        $holder = new \stdClass;
        $holder->failure = new \RuntimeException('nested '.self::SECRET);
        $holder->when = new \DateTimeImmutable('2022-08-15T22:12:32+00:00');
        $holder->dto = new SecretiveDto('bob', 'private-password');

        $scrubbed = Scrubber::processMessage(['holder' => $holder]);

        $this->assertSame('RuntimeException', $scrubbed['holder']['failure']['class']);
        $this->assertSame('nested **redacted**', $scrubbed['holder']['failure']['message']);
        $this->assertSame('2022-08-15T22:12:32+00:00', $scrubbed['holder']['when']);
        $this->assertSame(['name' => 'bob'], $scrubbed['holder']['dto']);
    }

    public function test_enums_and_array_objects_keep_their_existing_representation(): void
    {
        $scrubbed = Scrubber::processMessage([
            'backed' => BackedStatus::Live,
            'pure' => PureStatus::Draft,
            'array_object' => new \ArrayObject(['token' => self::SECRET, 'n' => 1]),
        ]);

        $this->assertSame('live', $scrubbed['backed']);
        $this->assertSame(['name' => 'Draft'], $scrubbed['pure']);
        $this->assertSame(['token' => '**redacted**', 'n' => 1], $scrubbed['array_object']);
    }

    public function test_an_array_object_over_an_object_keeps_its_private_state_private(): void
    {
        // getArrayCopy() of such storage includes NUL-mangled non-public names.
        $scrubbed = Scrubber::processMessage(['wrapped' => new \ArrayObject(new MixedVisibility)]);

        $this->assertSame(['pub' => 'public-value'], $scrubbed['wrapped']);
    }

    public function test_no_live_object_survives_in_the_result(): void
    {
        $scrubbed = Scrubber::processMessage([
            'e' => new \RuntimeException('x', 0, new \LogicException('y')),
            'd' => new \DateTimeImmutable,
            's' => new StringableThing,
            'j' => new SecretiveDto('a', 'b'),
            'o' => new MixedVisibility,
            'nested' => [new \stdClass],
        ]);

        array_walk_recursive($scrubbed, function ($value) {
            $this->assertIsNotObject($value);
        });
    }

    public function test_a_guzzle_cookie_is_logged_by_class_only(): void
    {
        $cookie = new SetCookie(['Name' => 'sid', 'Value' => 'cookie-value-sentinel', 'Domain' => 'a.b']);

        $this->assertSame(
            ['c' => '[object GuzzleHttp\Cookie\SetCookie]'],
            Scrubber::processMessage(['c' => $cookie])
        );
    }

    public function test_items_of_a_collection_are_normalized_like_array_entries(): void
    {
        $items = [
            'uri' => new Uri('http://user:uri-password@h/'),
            'request' => Request::create('/?q=1', 'POST', ['password' => 'input-sentinel']),
            'nested' => collect(['uri' => new Uri('http://user:uri-password@h/')]),
            'plain' => 1,
        ];
        $expected = [
            'uri' => '[object GuzzleHttp\Psr7\Uri]',
            'request' => '[object Illuminate\Http\Request]',
            'nested' => ['uri' => '[object GuzzleHttp\Psr7\Uri]'],
            'plain' => 1,
        ];

        $this->assertSame(['x' => $expected], Scrubber::processMessage(['x' => collect($items)]));
        $this->assertSame(['x' => $expected], Scrubber::processMessage(['x' => LazyCollection::make($items)]));
    }

    public function test_a_collection_keeps_its_items_own_serialization(): void
    {
        $arrayable = new class implements Arrayable
        {
            public string $hidden = 'public-but-not-in-the-array';

            public function toArray(): array
            {
                return ['shown' => 1];
            }
        };
        $overriding = new class(['hidden']) extends Collection
        {
            public function jsonSerialize(): array
            {
                return ['shown' => 2];
            }
        };

        $this->assertSame(
            ['x' => [['shown' => 1]], 'y' => ['shown' => 2]],
            Scrubber::processMessage(['x' => collect([$arrayable]), 'y' => $overriding])
        );
    }
}
