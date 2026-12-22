<?php

namespace YorCreative\Scrubber\Strategies\ContentProcessingStrategy\Traits;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Jsonable;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use Illuminate\Support\LazyCollection;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Services\ScrubberService;
use YorCreative\Scrubber\Strategies\RegexLoader\Loaders\SecretLoader;

trait ProcessArrayTrait
{
    /**
     * Levels of nesting kept, counting the top-level array as the first.
     * Monolog's own formatters keep 9, so ordinary output never reaches this;
     * it bounds the work a pathologically deep structure can cause.
     */
    private const MAX_DEPTH = 64;

    /** Replaces an array or object nested deeper than MAX_DEPTH. */
    private const DEPTH_MARKER = '[depth limit reached]';

    /** Replaces an array or object that contains itself, where it recurs. */
    private const RECURSION_MARKER = '[recursion]';

    /**
     * The default for scrubber.max_items: items (array entries, at any depth)
     * one call walks before it stops entering arrays and objects. Shared
     * children are walked once per path to them, so a small graph can
     * otherwise stand for exponential work and output. Far above any ordinary
     * log record or document; scalars are scrubbed and kept after it, and so
     * is an exception (see scrubException()).
     */
    private const MAX_ITEMS = 100000;

    /** Items an exception may always use, however little of the limit is left. */
    private const EXCEPTION_ITEMS = 1000;

    /** Items all the exceptions in one call may use past the limit. */
    private const EXCEPTION_RESERVE = 25000;

    /** Strings remembered as clean by one call, to bound its memory. */
    private const MAX_CLEAN = 25000;

    /** Replaces an array or object reached after the item limit. */
    private const ITEM_LIMIT_MARKER = '[item limit reached]';

    /** Monolog's NormalizerFormatter::SIMPLE_DATE. */
    private const DATE_FORMAT = 'Y-m-d\TH:i:sP';

    /**
     * HTTP messages are logged by class name only. This deliberately departs
     * from Monolog, which would log a Symfony (and so Laravel) Request or
     * Response through __toString(): the method, URI, every header including
     * Authorization, the decrypted cookies (session id, XSRF token) and the
     * raw body. Laravel's HTTP client Response wraps a PSR-7 message without
     * implementing its interface and renders the raw body the same way, so it
     * and its Request are named too. The parts of a message render the same
     * data: a HeaderBag (and ResponseHeaderBag) every header including Cookie
     * and Set-Cookie, a Cookie its value, a URI its userinfo and query.
     * A PSR-7 stream's __toString() reads the whole body into memory and
     * consumes a stream that cannot seek, so it is never called. Patterns
     * cannot be relied on to find all of that, and v3.10 logged these as
     * near-empty JSON. Guzzle's SetCookie renders its value like Symfony's
     * Cookie. (A ServerBag is not Stringable and has no public
     * properties, so it is logged as an empty array, as before.) Checked by
     * name, so none of these packages is a dependency.
     */
    private const OPAQUE_TYPES = [
        'Symfony\Component\HttpFoundation\Request',
        'Symfony\Component\HttpFoundation\Response',
        'Symfony\Component\HttpFoundation\HeaderBag',
        'Symfony\Component\HttpFoundation\Cookie',
        'Psr\Http\Message\MessageInterface',
        'Psr\Http\Message\StreamInterface',
        'Psr\Http\Message\UriInterface',
        'League\Uri\Contracts\UriInterface',
        'Illuminate\Support\Uri',
        'Illuminate\Support\UriQueryString',
        'GuzzleHttp\Cookie\SetCookie',
        'Illuminate\Http\Client\Request',
        'Illuminate\Http\Client\Response',
    ];

    /**
     * Match decoded keys and leaves so JSON escaping cannot change their bytes
     * or pattern boundaries. Preserve unredacted scalar types. Objects are
     * normalized first, as Monolog's NormalizerFormatter would (see
     * normalizeObject()), so none reaches a formatter that could render
     * unscrubbed state from it.
     */
    public function processArray(array $content): array
    {
        // Build the pattern repository before any per-value catch can see a
        // failure: a strict-mode secret provider failure must reach the caller,
        // and must not be retried for every key and leaf. Not while secrets
        // are loading, though: every leaf fails closed then (see scan()), and
        // building now would only cache a repository without them.
        if (! SecretLoader::isLoading()) {
            app(RegexRepository::class);
        }

        return $this->processArrayRecursively($content);
    }

    public function processArrayRecursively(array $content): array
    {
        // State for this one call: the items it may still walk, and strings
        // it has already scanned and found clean (see scrubString()).
        $limit = (int) (config('scrubber.max_items') ?? self::MAX_ITEMS);
        $walk = (object) ['remaining' => $limit > 0 ? $limit : PHP_INT_MAX, 'reserve' => self::EXCEPTION_RESERVE, 'clean' => []];

        return ScrubberService::withDecryptedSecrets(fn () => $this->scrubArray($content, 1, [], $walk));
    }

    /**
     * @param  array<string, true>  $ancestors  the references and objects
     *                                          enclosing $content, by identity
     */
    private function scrubArray(array $content, int $level, array $ancestors, \stdClass $walk): array
    {
        $result = [];
        $repeats = [];
        $isList = array_is_list($content);

        foreach ($content as $key => $value) {
            $walk->remaining--;

            // PHP casts numeric-string keys to integers, so both key types
            // must be scrubbed when they contain credentials. A position in a
            // list is not data.
            $newKey = $isList ? $key : $this->freeKey($this->sanitizeKey($key, $walk), $result, $repeats);

            // Plain arrays cannot contain themselves; only a reference can
            // close a cycle, and it is the same reference each time round.
            if (is_array($value) && ($reference = \ReflectionReference::fromArrayElement($content, $key)) !== null) {
                $id = 'r'.$reference->getId();

                if (isset($ancestors[$id])) {
                    $result[$newKey] = self::RECURSION_MARKER;

                    continue;
                }

                $result[$newKey] = $this->scrubValue($value, $level + 1, [...$ancestors, $id => true], $walk);

                continue;
            }

            $result[$newKey] = $this->scrubValue($value, $level + 1, $ancestors, $walk);
        }

        return $result;
    }

    /**
     * @param  array<string, true>  $ancestors
     */
    private function scrubValue(mixed $value, int $level, array $ancestors, \stdClass $walk): mixed
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value) && ! is_object($value)) {
            return $this->sanitizeLeafValue($value, $walk);
        }

        if ($level > self::MAX_DEPTH) {
            return self::DEPTH_MARKER;
        }

        if ($value instanceof \Throwable && ! $value instanceof \JsonSerializable && $walk->remaining < self::EXCEPTION_ITEMS && $walk->reserve > 0) {
            return $this->scrubException($value, $level, $ancestors, $walk);
        }

        if ($walk->remaining <= 0) {
            return self::ITEM_LIMIT_MARKER;
        }

        if (is_object($value)) {
            $id = 'o'.spl_object_id($value);

            if (isset($ancestors[$id])) {
                return self::RECURSION_MARKER;
            }

            try {
                $normalized = $this->normalizeObject($value);
            } catch (\Throwable) {
                // The object's own serialization code failed. Only its class
                // is safe to show: the failure's message could hold anything.
                return '[unserializable '.get_debug_type($value).']';
            }

            // jsonSerialize() may hand back another object: that one sits a
            // level further down, so a chain of them still meets the limit.
            return $this->scrubValue(
                $normalized,
                is_object($normalized) ? $level + 1 : $level,
                [...$ancestors, $id => true],
                $walk
            );
        }

        return $this->scrubArray($value, $level, $ancestors, $walk);
    }

    /**
     * Scrub an exception on a reserve of its own when the item limit is all
     * but used up. It is usually the reason for the record, its size is
     * bounded, and it must not be lost to a long list logged ahead of it. The
     * reserve is bounded in turn, for a list of exceptions.
     *
     * @param  array<string, true>  $ancestors
     */
    private function scrubException(\Throwable $exception, int $level, array $ancestors, \stdClass $walk): mixed
    {
        $remaining = $walk->remaining;
        $reserve = $walk->reserve;
        $walk->remaining = self::EXCEPTION_ITEMS;

        try {
            return $this->scrubValue($exception, $level, $ancestors, $walk);
        } finally {
            $used = self::EXCEPTION_ITEMS - $walk->remaining;
            $walk->remaining = $remaining - $used;
            // Not from what is left now: a previous exception's items are in
            // $used, and were already taken off.
            $walk->reserve = $reserve - $used;
        }
    }

    /**
     * Reduce an object to the data Monolog's NormalizerFormatter would log for
     * it, without the [class => data] wrapper, and HTTP messages excepted
     * (see OPAQUE_TYPES). The result may still hold
     * objects -- a serializer's output, an exception's previous one -- which
     * scrubValue() normalizes in turn. Nothing non-public is ever read.
     */
    private function normalizeObject(object $value): mixed
    {
        if ($this->isOpaque($value)) {
            return '[object '.get_debug_type($value).']';
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(self::DATE_FORMAT);
        }

        if ($value instanceof \Throwable && ! $value instanceof \JsonSerializable) {
            return $this->normalizeException($value);
        }

        if ($value instanceof Enumerable && $this->serializesItsItems($value)) {
            return array_map($this->collectionItem(...), $value->all());
        }

        if ($value instanceof \JsonSerializable) {
            return $value->jsonSerialize();
        }

        if ($value instanceof \Stringable) {
            return $value->__toString();
        }

        // What json_encode() gives these, as before; the rest have no JSON
        // contract and are described by their public properties.
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \ArrayObject || $value instanceof \ArrayIterator) {
            // Storage wrapping an object carries its non-public properties
            // under NUL-prefixed names; those stay out.
            return array_filter(
                $value->getArrayCopy(),
                static fn (int|string $key): bool => ! str_starts_with((string) $key, "\0"),
                ARRAY_FILTER_USE_KEY
            );
        }

        return $this->publicPropertiesOf($value);
    }

    /**
     * Whether a collection's jsonSerialize() is Laravel's own, which serializes
     * its items on the spot: an HTTP message among them would arrive here as
     * its string or input array, past the OPAQUE_TYPES check. A collection
     * overriding it decides for itself what it shows.
     */
    private function serializesItsItems(Enumerable $collection): bool
    {
        return in_array(
            (new \ReflectionMethod($collection, 'jsonSerialize'))->class,
            [Collection::class, LazyCollection::class],
            true
        );
    }

    /**
     * A collection's item, still an object where scrubValue() has a rule for
     * it, and otherwise as the collection's jsonSerialize() would give it.
     */
    private function collectionItem(mixed $item): mixed
    {
        return match (true) {
            ! is_object($item), $item instanceof \JsonSerializable, $this->isOpaque($item) => $item,
            $item instanceof Jsonable => json_decode($item->toJson(), true),
            $item instanceof Arrayable => $item->toArray(),
            default => $item,
        };
    }

    private function isOpaque(object $value): bool
    {
        foreach (self::OPAQUE_TYPES as $type) {
            if ($value instanceof $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Monolog's exception shape: class, message, code, location, and a trace of
     * file:line strings -- never call arguments, which can hold anything.
     */
    private function normalizeException(\Throwable $exception): array
    {
        $trace = [];

        foreach ($exception->getTrace() as $frame) {
            if (isset($frame['file'])) {
                $trace[] = $frame['file'].':'.($frame['line'] ?? 0);
            }
        }

        $data = [
            // get_debug_type() names an anonymous class without its file path.
            'class' => get_debug_type($exception),
            'message' => $exception->getMessage(),
            'code' => (int) $exception->getCode(),
            'file' => $exception->getFile().':'.$exception->getLine(),
            'trace' => $trace,
        ];

        if (($previous = $exception->getPrevious()) !== null) {
            // Normalized by scrubValue(), a level down, in this same shape.
            $data['previous'] = $previous;
        }

        return $data;
    }

    /**
     * get_object_vars() honours calling scope, so a static closure bound to no
     * class sees only the public properties of whatever object it is given.
     */
    private function publicPropertiesOf(object $value): array
    {
        $reader = \Closure::bind(
            static fn (object $object): array => get_object_vars($object),
            null,
            null
        );

        return $reader($value);
    }

    /**
     * Sanitize a leaf value, preserving its scalar type when nothing was redacted.
     *
     * Numbers and booleans are still scanned -- a card number or account id may
     * well be stored as an int, and skipping non-strings would silently stop
     * redacting it. Only an untouched value keeps its original type; once a value
     * has been redacted it necessarily becomes a string, because the redaction
     * marker is one.
     */
    private function sanitizeLeafValue(mixed $value, \stdClass $walk): mixed
    {
        $original = (string) $value;

        try {
            $sanitized = $this->scrubString($original, $walk);
        } catch (\Throwable $e) {
            // Fail closed: a value that could not be scanned may still hold a
            // secret. Pattern failures were already reported by autoSanitize();
            // this is an error inside the scrubber itself, reported by class
            // only -- the value, or its key, can be the secret.
            ScrubberService::reportUnexpectedFailure('array value', ScrubberService::failureClass($e));

            return config('scrubber.redaction');
        }

        // Only true scalars keep their original type. A resource has always
        // been recorded in its string form, so it stays a string.
        if ($sanitized === $original && (is_int($value) || is_float($value) || is_bool($value))) {
            return $value;
        }

        return $sanitized;
    }

    /**
     * Sanitize an array key, keeping its original type when nothing was redacted.
     *
     * A redacted key is necessarily a string, because the redaction marker is one.
     */
    private function sanitizeKey(int|string $key, \stdClass $walk): int|string
    {
        $original = (string) $key;

        try {
            $sanitized = $this->scrubString($original, $walk);
        } catch (\Throwable $e) {
            // Fail closed, as for values.
            ScrubberService::reportUnexpectedFailure('array key', ScrubberService::failureClass($e));

            return config('scrubber.redaction');
        }

        return $sanitized === $original ? $key : $sanitized;
    }

    /**
     * $key, or $key#2, #3 and so on when an entry already has it: two keys
     * redacted to the same marker must not drop one of their values.
     *
     * @param  array<int|string, int>  $repeats  the last number given to each
     *                                           key, so the search for a free
     *                                           one goes on from there
     */
    private function freeKey(int|string $key, array $taken, array &$repeats): int|string
    {
        $free = $key;

        while (array_key_exists($free, $taken)) {
            $repeats[$key] = ($repeats[$key] ?? 1) + 1;
            $free = $key.'#'.$repeats[$key];
        }

        return $free;
    }

    /**
     * autoSanitize() $text, skipping the scan for a string this call already
     * found clean. Keys repeat across rows, and a shared object is reached
     * once per path, so most strings recur; only a clean result is
     * remembered, so every redaction is still made and counted.
     */
    private function scrubString(string $text, \stdClass $walk): string
    {
        if (isset($walk->clean[$text])) {
            return $text;
        }

        $sanitized = $text;
        ScrubberService::autoSanitize($sanitized);

        if ($sanitized === $text && count($walk->clean) < self::MAX_CLEAN) {
            $walk->clean[$text] = true;
        }

        return $sanitized;
    }
}
