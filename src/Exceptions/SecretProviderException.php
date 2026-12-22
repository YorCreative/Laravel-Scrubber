<?php

namespace YorCreative\Scrubber\Exceptions;

use Aws\Exception\AwsException;
use Exception;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * A secret provider or one of its secrets failed to load.
 *
 * Diagnostics built with failure() or fromThrowable() are safe to log and to
 * keep: their message is assembled only from a provider name, a subject (a
 * secret or directory name, or an entry's position) and a failure category
 * (a fixed phrase or an exception class), never from an upstream response,
 * an upstream exception message or a secret value. Names are cleaned of
 * control characters and capped in length. A SecretProviderException built
 * any other way -- by a client, or by third-party code -- carries no such
 * guarantee, so it is only ever reported by its class.
 */
class SecretProviderException extends Exception
{
    /**
     * Longest name reflected into a diagnostic.
     */
    public const MAX_NAME_LENGTH = 100;

    /**
     * The category of a secret that exists but has no value to read: every
     * version deleted, destroyed or disabled. Discovery skips one, since
     * providers go on listing it; a configured key without one is a failure.
     */
    public const NO_CURRENT_VERSION = 'no current version';

    protected ?string $provider = null;

    protected ?string $subject = null;

    protected ?string $category = null;

    protected string $action = 'load';

    /**
     * See because().
     */
    private ?string $cause = null;

    public function __construct($message = '', $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    /**
     * A safe diagnostic:
     * "Scrubber: failed to {action} {subject} from provider {provider}: {category}".
     *
     * @param  string|null  $provider  the provider's registry key (or class); null when not known
     * @param  string  $category  what went wrong: a fixed phrase, or the class of the exception caught
     * @param  string|null  $subject  built with secret(), directory(), entry() or row(); null for the provider as a whole
     * @param  string  $action  the verb: load, retrieve, list, read
     */
    public static function failure(?string $provider, string $category, ?string $subject = null, string $action = 'load'): self
    {
        $provider = $provider === null ? null : self::safeName($provider);
        $subject = $subject === null ? null : self::clean($subject);
        $category = self::clean($category);

        $exception = new self(
            "Scrubber: failed to {$action} ".($subject ?? 'secrets')
            .($provider === null ? '' : " from provider {$provider}")
            .": {$category}"
        );
        $exception->describe($provider, $subject, $category, $action);

        return $exception;
    }

    /**
     * The safe diagnostic for a caught failure. One that is already safe
     * keeps its own subject and category, gaining the provider and the
     * subject given here where it lacked them; anything else is reported by
     * the class of its cause (see categoryOf()). Either way a new exception is returned, with no
     * previous exception.
     *
     * @param  string|null  $subject  see failure()
     */
    public static function fromThrowable(?string $provider, #[\SensitiveParameter] Throwable $failure, ?string $subject = null, string $action = 'load'): self
    {
        if ($failure instanceof self && $failure->isDescribed()) {
            return self::fromMetadata($failure->toMetadata(), $provider, $subject);
        }

        return self::failure($provider, self::categoryOf($failure), $subject, $action);
    }

    /**
     * Name what went wrong with a fixed phrase, for an exception whose message
     * is not safe to report: a diagnostic made from it carries the phrase as
     * its category.
     */
    public function because(string $category): static
    {
        $this->cause = $category;

        return $this;
    }

    /**
     * Whether a failed read only says the secret has no value to load.
     */
    public static function isWithoutValue(#[\SensitiveParameter] Throwable $failure): bool
    {
        return self::categoryOf($failure) === self::NO_CURRENT_VERSION;
    }

    /**
     * What a failure may be reported as: the phrase a client gave it, or the
     * class of the failure behind it -- the clients wrap what they catch, and
     * their own class would say nothing -- with the HTTP status when there was
     * an answer. Never a message.
     */
    private static function categoryOf(#[\SensitiveParameter] Throwable $failure): string
    {
        while ($failure instanceof self) {
            if (($category = $failure->cause ?? $failure->category) !== null) {
                return $category;
            }

            if ($failure->getPrevious() === null) {
                break;
            }

            $failure = $failure->getPrevious();
        }

        $status = match (true) {
            $failure instanceof RequestException => $failure->getResponse()?->getStatusCode(),
            $failure instanceof AwsException => $failure->getStatusCode(),
            default => null,
        };

        return get_class($failure).($status === null ? '' : " (HTTP {$status})");
    }

    /**
     * Subject for a named secret, e.g. "secret 'db'".
     */
    public static function secret(string $name): string
    {
        return "secret '".self::safeName($name)."'";
    }

    /**
     * Subject for a directory of secrets, e.g. "directory 'app/'".
     */
    public static function directory(string $path): string
    {
        return "directory '".self::safeName($path)."'";
    }

    /**
     * Subject for the nth item (1-based) a provider returned. Use it where the
     * item's own name cannot be trusted or may hold JSON field text.
     */
    public static function entry(int $position): string
    {
        return "entry {$position}";
    }

    /**
     * Subject for the nth row (1-based) of a provider's listing.
     */
    public static function row(int $position): string
    {
        return "row {$position}";
    }

    /**
     * A name as it may appear in a diagnostic: valid UTF-8, every control or
     * invisible formatting character replaced with "?", and at most
     * MAX_NAME_LENGTH characters.
     */
    public static function safeName(string $name): string
    {
        $name = self::clean($name);

        return mb_strlen($name) > self::MAX_NAME_LENGTH
            ? mb_substr($name, 0, self::MAX_NAME_LENGTH - 3).'...'
            : $name;
    }

    protected static function clean(string $text): string
    {
        return preg_replace('/\p{C}/u', '?', mb_scrub($text, 'UTF-8')) ?? '?';
    }

    protected function describe(?string $provider, ?string $subject, string $category, string $action = 'load'): void
    {
        $this->provider = $provider;
        $this->subject = $subject;
        $this->category = $category;
        $this->action = $action;
    }

    /**
     * Whether this diagnostic was built from safe metadata only.
     */
    public function isDescribed(): bool
    {
        return $this->category !== null;
    }

    public function getProvider(): ?string
    {
        return $this->provider;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    public function getCategory(): ?string
    {
        return $this->category;
    }

    /**
     * The metadata of a safe diagnostic, as scalars: what a long-lived worker
     * may keep instead of the exception object, whose trace holds the
     * arguments of the request it was raised in.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function toMetadata(): array
    {
        return [
            'provider' => $this->provider,
            'subject' => $this->subject,
            'category' => $this->category ?? get_class($this),
            'action' => $this->action,
        ];
    }

    /**
     * Rebuild a safe diagnostic from toMetadata(), with this call's trace.
     *
     * @internal
     *
     * @param  array<string, mixed>  $metadata
     * @param  string|null  $provider  used when the metadata names none
     * @param  string|null  $subject  used when the metadata names none; see failure()
     */
    public static function fromMetadata(array $metadata, ?string $provider = null, ?string $subject = null): self
    {
        $provider = $metadata['provider'] ?? $provider;

        if (isset($metadata['depth'])) {
            return new SecretDepthLimitException(...$metadata['depth'], provider: $provider);
        }

        return self::failure($provider, $metadata['category'], $metadata['subject'] ?? $subject, $metadata['action']);
    }
}
