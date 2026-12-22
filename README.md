<br />
<br />
<div align="center">
  <a href="https://github.com/YorCreative">
    <img src="content/logo-2-color.png" alt="Logo" width="128" height="128">
  </a>
</div>
<h3 align="center">Laravel Scrubber</h3>

<div align="center">
<a href="https://github.com/YorCreative/Laravel-Scrubber/blob/main/LICENSE.md"><img alt="GitHub license" src="https://img.shields.io/github/license/YorCreative/Laravel-Scrubber"></a>
<a href="https://github.com/YorCreative/Laravel-Scrubber/stargazers"><img alt="GitHub stars" src="https://img.shields.io/github/stars/YorCreative/Laravel-Scrubber"></a>
<a href="https://github.com/YorCreative/Laravel-Scrubber/issues"><img alt="GitHub issues" src="https://img.shields.io/github/issues/YorCreative/Laravel-Scrubber"></a>
<a href="https://github.com/YorCreative/Laravel-Scrubber/network"><img alt="GitHub forks" src="https://img.shields.io/github/forks/YorCreative/Laravel-Scrubber"></a>
<img alt="Packagist Downloads" src="https://img.shields.io/packagist/dt/YorCreative/Laravel-Scrubber?color=green">
<a href="https://github.com/YorCreative/Laravel-Scrubber/actions/workflows/phpunit.yml"><img alt="PHPUnit" src="https://github.com/YorCreative/Laravel-Scrubber/actions/workflows/phpunit.yml/badge.svg"></a>
</div>

A Laravel package to scrub sensitive information that breaks operational security policies from being leaked on
accident ~~_or not_~~ by developers.

## Requirements

- PHP 8.2, 8.3, 8.4, or 8.5
- Laravel 12.x or 13.x
- Monolog 3, which Laravel 12 and 13 already require

## Installation

install the package via composer:

```bash
composer require yorcreative/laravel-scrubber
```

Publish the packages assets.

```bash
php artisan vendor:publish --provider="YorCreative\Scrubber\ScrubberServiceProvider"
```

## Configuration

Adjust the configuration file to suite your application, located in `/config/scrubber.php`.

```php
return [
    /**
     * Specify the string to use to redact the data
     */
    'redaction' => '**redacted**',

    'secret_manager' => [
        'key' => env('APP_KEY'),       // Raw, or base64 with a "base64:" prefix
        'cipher' => 'AES-256-CBC',
        'enabled' => false,
        'continue_on_failure' => true, // See "Failure Handling"
        'retry_after' => 30,           // See "Failure Handling"
        'min_length' => 0,             // See "Short Values"
        'providers' => [
            // See "Secret Manager Providers" section for full configuration options
            'gitlab' => ['enabled' => false, /* ... */],
            'aws' => ['enabled' => false, /* ... */],
            'vault' => ['enabled' => false, /* ... */],
            'azure' => ['enabled' => false, /* ... */],
            'google' => ['enabled' => false, /* ... */],
        ],
    ],

    /**
     * Specify the regexes to load
     * You can use a wildcard (*) to load all regexes in all `custom_regex_namespaces` and the default core regexes.
     * Otherwise, specify the regexes you want to load either by qualified class name or by unqualified (base) class name,
     * which will then search the `custom_regex_namespaces` and the default core regexes for a match.
     */
    'regex_loader' => ['*'],
    
    /**
     * Specify regex patterns to exclude from loading when using the regex loader
     * This allows fine-grained control over which regex patterns are loaded, especially useful when using wildcard (*) in regex_loader
     * 
     * You can exclude patterns using any of these formats:
     * - Fully qualified class name (e.g., 'YorCreative\Scrubber\RegexCollection\GoogleApi')
     * - Base class name (e.g., 'GoogleApi', 'EmailAddress')
     * - Pattern constant from RegexCollection (e.g., RegexCollection::$GOOGLE_API)
     * - Custom namespace class (e.g., 'App\Scrubber\RegexCollection\HerokuApiKey')
     * 
     * Example:
     * [
     *     'GoogleApi',
     *     'YorCreative\Scrubber\RegexCollection\EmailAddress',
     *     RegexCollection::$HEROKU_API_KEY,
     *     'App\Scrubber\RegexCollection\HerokuApiKey'
     * ]
     */
    'exclude_regex' => [],


    /**
     * Specify namespaces from which regexes will be loaded when using the wildcard (*)
     * for the regex_loader or where you use unqualified class names.
     */
    'custom_regex_namespaces' => [
       'App\\Scrubber\\RegexCollection',
    ],

    /**
     * Specify config keys for which the values will be scrubbed
     * You should use the dot notation to specify the keys
     * You can use wildcards (*) to match multiple keys
     *
     *  - 'database.connections.*.password'
     *  - 'app.secrets.*'
     *  - 'app.some.nested.key'
     */
    'config_loader' => [
        '*token',
        '*key',
        '*secret',
        '*password',
    ],

    /**
     * Minimum character length for config values to be treated as scrubbable.
     * Values shorter than this will be ignored to prevent overly aggressive
     * scrubbing (e.g., Livewire's release_token defaults to 'a').
     */
    'config_loader_min_length' => 4,

    /**
     * Config key patterns to exclude from scrubbing.
     * Supports wildcards (*) via Str::is().
     */
    'config_loader_exclusions' => [
        'cache.stores.session.key', // "_cache" in Laravel 13, not a secret
    ],

    /**
     * How many array entries one call scrubs before a further array or object
     * is replaced with "[item limit reached]". 0 removes the limit.
     */
    'max_items' => 100000,

    /**
     * The log channels to scrub: false (the default) scrubs none, ['*'] every
     * channel in config/logging.php, or a list of channel names.
     */
    'tap_channels' => false,

    /**
     * Dispatch a SensitiveDataDetected event for each pattern that matches.
     */
    'events' => [
        'enabled' => false,
    ],
];
```

## Usage

The scrubber can be utilized in two ways, the first one being a Log scrubber. A tap is added to detect and sanitize any
sensitive information from hitting a log file. The second way is to integrate into your application and utilize the
Scrubber directly. This way is particular useful if you, for example, would like to detect and sanitize any messages on
a messaging platform.

### Logging Detection & Sanitization

Log scrubbing is off until you opt in: the config ships with `'tap_channels' => false`. Scrub every channel, or only the ones you name (see [Log Channel Opt-in](#log-channel-opt-in)):

```php
// config/scrubber.php
'tap_channels' => ['*'],                   // every channel in config/logging.php
'tap_channels' => ['single', 'papertrail'], // or only these channels
```

With a channel tapped:

```php
Log::info('some message', [
    'context' => 'accidental',
    'leak_of' => [
        'jwt' => '<insert jwt token here>'
    ]
])

// testing.INFO: some message {"context":"accidental","leak_of":{"jwt": '**redacted**'}} 

Log::info('<insert jwt token here>')

// testing.INFO: **redacted**  
```

#### How the tap scrubs a channel

The package adds `ScrubberTap` to the end of each selected channel's `tap` list. Taps your application already lists keep running, in their order, before it, and `ScrubberTap` is never added twice (if you list it yourself, your position is kept).

The tap scrubs at each handler in a channel's chain: the top-level handler and every handler it wraps (`FingersCrossedHandler`, which Laravel's `action_level` adds, `GroupHandler`, `BufferHandler`, and the other Monolog wrappers). The scrubber runs after the processors already on each handler, so a processor on an inner handler can't add unscrubbed data, and a batch sent to a handler that skips its processors (Elasticsearch, Elastica, Loggly) was already scrubbed further up. A channel with wrappers therefore scrubs each record more than once. A wrapper given a factory closure (`FingersCrossedHandler`, `SamplingHandler`, `FilterHandler`) builds its handler later, so the tap replaces the factory with one that scrubs the handler it builds the same way. A handler shared by several tapped channels, as on a stack channel, gets the scrubber only once.

A handler with no processor stack of its own (one implementing only Monolog's `HandlerInterface`) is wrapped in a `ProcessingWrapper` (a `GroupHandler` that keeps the handler's own bubbling decision) that scrubs records before passing them on, so it never receives them unscrubbed. Such a channel's `getHandlers()` returns the wrapper, not the handler, so an `instanceof` check against the handler's class no longer matches there. The wrapper forwards `getFormatter()` and `setFormatter()` to the handler when it implements `FormattableHandlerInterface`, as Monolog's own `HandlerWrapper` does, and throws a `LogicException` otherwise. `NullHandler` and `NoopHandler` are left alone, since they discard every record.

A handler that empties its processor stack but refuses a new processor keeps working: its processors are moved into a `ProcessingWrapper` in front of it, where they run in their original order, only for records the handler accepts, and then the scrubber runs. Code that inspects that handler's processors afterwards finds none. On a Monolog channel, installing the tap never throws, so it never makes Laravel switch the channel to its emergency logger.

Supported, meaning every record is scrubbed after every processor that can add data to it:

- the wrappers above and their subclasses: `GroupHandler` (including `WhatFailureGroupHandler`, which Laravel's stack `ignore_exceptions` uses, and `FallbackGroupHandler`), `FingersCrossedHandler`, `BufferHandler`, `SamplingHandler`, `FilterHandler`, `OverflowHandler` and `HandlerWrapper`, and handlers built by their factory closures;
- a handler with up to 256 processors;
- stack channels, and records delivered one at a time or in batches.

Not supported, meaning data added there can reach the log unscrubbed:

- a handler with more than 256 processors, or whose processor stack never reports itself empty: the scrubber runs before its processors, in a wrapper in front of it;
- custom wrappers not listed above, and data a handler adds in `handle()` or `write()` or through its formatter;
- handlers or processors added after `ScrubberTap` runs, for example by a tap listed after it;
- a channel made with `Log::build()`, even with `'*'`: Laravel takes no taps from the array it is given. Tap it by hand: `tap(Log::build([...]), new \YorCreative\Scrubber\Handlers\ScrubberTap)`;
- a channel name that isn't defined in `config/logging.php`: Laravel writes its messages through its emergency logger;
- a `custom` channel whose logger isn't a Monolog logger: it has no handlers to tap, so Laravel logs that channel through its emergency logger, unscrubbed. List the other channels in `tap_channels` by name instead of using `'*'`, and pass this one's messages through `Scrubber::processMessage()` yourself.

A wrapper that holds only the scrubber scrubs every record it receives, even one its inner handler then ignores, so such records still count in the statistics and fire events.

#### What gets scrubbed

Array keys redacted to the same text are numbered, `**redacted**`, `**redacted**#2` and so on, so no entry is lost. On a tapped channel, the scrubber redacts the record's message and every key and scalar value in its `context` and `extra` (a number or boolean is scanned as text; if part of it matches, it becomes a string with that part redacted), including data Laravel's `Context` adds to `extra`. It does not touch the channel name, level or date, data a formatter adds, or logs that never pass through a tapped channel's handlers, such as an error tracker's own SDK.

Every pattern ignores ASCII letter case. Regex classes are regular expressions; config values and secrets are matched as literal text. A value is only found as written: an encoded or transformed copy of it (Base64, URL-encoded, split across fields) is different text and is not redacted.

Objects in `context` and `extra`, and in arrays passed to `Scrubber::processMessage()`, are first converted the way Monolog's `NormalizerFormatter` converts them, and the result is scrubbed. No live object reaches a later handler or the formatter:

| Value | Logged as |
|-------|-----------|
| Exception | `class`, `message`, `code`, `file` (`path:line`), `trace` (a list of `path:line`) and, if present, `previous` in the same shape. The message is scrubbed like any other string. |
| Date (`DateTimeInterface`, including Carbon) | A string in `Y-m-d\TH:i:sP` format. Microseconds are dropped. |
| `JsonSerializable` | Its `jsonSerialize()` data |
| `Stringable` | Its string |
| Backed enum | Its value |
| `ArrayObject`, `ArrayIterator` | Their array copy |
| HTTP request or response (Symfony, Laravel, Laravel HTTP client, PSR-7), and parts of one: Symfony `HeaderBag` (including `ResponseHeaderBag`) and `Cookie`, Guzzle `SetCookie`, PSR-7 `StreamInterface` and `UriInterface`, Laravel's `Uri` and `UriQueryString`, League's `UriInterface` | `[object Class]` only. Their string form would carry headers, cookies, the body or a URI's user info and query. A stream is never read, so logging one does not consume it. A Symfony `ServerBag` is logged as an empty array, as before. An HTTP client exception (Guzzle's or Laravel's `RequestException`) is an exception, not one of these: its message, which often quotes the response body, is logged and pattern-scrubbed. |
| Laravel collection | Its items, each by the rules in this table, unless its class overrides `jsonSerialize()` |
| Any other object | Its public properties |

This changes what reaches your logs: an exception was logged as an empty array (`{"exception":[]}`, issue #28) and is now a scrubbed structure, written by `LineFormatter` as one line of JSON with a `trace` array instead of Laravel's `[stacktrace]` text. Dates were `date`/`timezone_type`/`timezone` arrays, and `Stringable` objects without `JsonSerializable` were their public properties. Handlers after the scrubber, such as Sentry, Bugsnag or Flare, see `context['exception']` as this array rather than a `Throwable` (it was an empty array before), so a channel that needs the live exception should not be tapped. Unlike Monolog, the converted value is not wrapped as `[Class => data]`, and a `JsonSerializable` exception is logged as its `jsonSerialize()` data.

Some values are replaced by a marker instead:

- `[depth limit reached]`: an array or object nested more than 64 levels deep;
- `[recursion]`: an array or object that contains itself;
- `[item limit reached]`: an array or object reached after `max_items` items (100,000 by default, `0` for no limit) have been scrubbed in one call. Strings, numbers and other scalars are always kept, and so are the first 25,000 items' worth of exceptions (a few hundred ordinary ones), except one that is `JsonSerializable`;
- `[unserializable Class]`: an object whose `jsonSerialize()` or `__toString()` threw.

### Direct Usage for Detection & Sanitization

```php
Scrubber::processMessage([
    'context' => 'accidental',
    'leak_of' => [
        'jwt' => '<insert jwt token here>'
    ]
]);
// [
//     "context" => "accidental"
//     "leak_of" => [
//         "jwt" => "**redacted**"
//     ]
// ];

Scrubber::processMessage('<insert jwt token here>');
// **redacted**
```

### Detection Statistics API

Track what patterns are matching and how often:

```php
// Get scrubbing statistics for the current request or job
$stats = Scrubber::getStats();
// ['total_scrubs' => 5, 'patterns_matched' => ['JsonWebToken' => 2, 'EmailAddress' => 3]]

// Test a string without modifying stats - useful for debugging
$result = Scrubber::test('Contact: john@example.com, SSN: 123-45-6789');
// [
//     'matched' => true,
//     'patterns' => ['EmailAddress' => 1, 'SocialSecurityNumber' => 1],
//     'scrubbed' => 'Contact: **redacted**, SSN: ***-**-****'
// ]

// Clear the current request's or job's statistics
Scrubber::resetStats();
```

Statistics cover the current request or job. A queue worker (`queue:work`, Horizon) starts every job with empty statistics, and Octane every request, so you don't need to reset them yourself. Jobs run with the `sync` driver, `dispatchSync()` or `dispatchNow()` count towards the request that ran them. If something resolves the scrubber on the base application before Octane serves its first request, for example by logging while it boots, that first request shares those statistics.

A hit is one non-empty regex match, or one run of overlapping occurrences of a secret. A value that several secrets hold counts once. The same unit is used by `getStats()`, `Scrubber::test()['patterns']` and the event's `hitCount`.

Patterns are keyed by class basename. Values loaded from a secret manager or by the config loader are matched by an anonymous class, so they appear under a generated name such as `SecretLoader.php:210$9d` or `ConfigLoader.php:70$0`. The name holds no secret, but it includes a source line number and can change between releases; do not rely on it. The same name is the event's `patternName`.

### Events

The scrubber can dispatch a `SensitiveDataDetected` event each time a pattern matches during scrubbing. This is
useful for alerting, metrics, or audit logging.

Enable events in your config:

```php
'events' => [
    'enabled' => true,
],
```

The event carries three public properties:

| Property | Type | Description |
|----------|------|-------------|
| `patternName` | `string` | The class basename of the matched pattern (e.g. `JsonWebToken`); see the note on secret and config values under [Detection Statistics API](#detection-statistics-api) |
| `hitCount` | `int` | Number of hits for that pattern in the content (see [Detection Statistics API](#detection-statistics-api)) |
| `context` | `string` | `log` for a record scrubbed by the log tap; otherwise `manual`, or the context set with `ScrubberService::setContext()` for the current request or job |

A record logged by a listener does not change the context of the record being scrubbed when the listener ran, and after a logged record the context set before it is restored. A `Scrubber::processMessage()` call made while a log record is being scrubbed (in a listener, say) reports `log`. A context set with `setContext()` does not carry into the next job or Octane request.

Register a listener in your `EventServiceProvider` or with the `Event` facade:

```php
use YorCreative\Scrubber\Events\SensitiveDataDetected;

Event::listen(SensitiveDataDetected::class, function (SensitiveDataDetected $event) {
    // $event->patternName  — e.g. 'JsonWebToken'
    // $event->hitCount     — e.g. 2
    // $event->context      — 'log' or 'manual'
});
```

## Log Channel Opt-in

This package provides you the ability to define through the configuration file what channels you want to scrub
specifically. By default (`'tap_channels' => false`), no log channel is scrubbed.

### Defining Log Channel Opt-in

To scrub every channel defined in `config/logging.php`, use the wildcard. It must be an entry of its own; a partial pattern such as `'daily*'` is treated as a channel name.

```php
'tap_channels' => ['*']
```

To opt in to one or more channels, list the channel(s) name into the `tap_channels` array in the config.

```php
'tap_channels' => [
    'single',
    'papertrail'
]
```

The tap is added after any `tap` entries the channel already has, which keep running (see [How the tap scrubs a channel](#how-the-tap-scrubs-a-channel)).

To disable tap logging functionality and use the package independently and not tap your Laravel application logging, modify the config file by setting the tap_channels field as follows:
```php
'tap_channels' => false
```

## Regex Class Opt-in

You have the ability through the configuration file to define what regex classes you want loaded into the application
when it is bootstrapped. By default, this package ships with a wildcard value.

### Regex Collection & Defining Opt-in

To opt in, utilize the static properties on
the [RegexCollection](https://github.com/YorCreative/Laravel-Scrubber/blob/main/src/Repositories/RegexCollection.php)
class.

```php
 'regex_loader' => [
        RegexCollection::$GOOGLE_API,
        RegexCollection::$AUTHORIZATION_BEARER,
        RegexCollection::$CREDIT_CARD_AMERICAN_EXPRESS,
        RegexCollection::$CREDIT_CARD_DISCOVER,
        RegexCollection::$CREDIT_CARD_VISA,
        RegexCollection::$JSON_WEB_TOKEN
    ],
```

> **Note**: The package includes 35 built-in patterns. See all available patterns in [RegexCollection.php](https://github.com/YorCreative/Laravel-Scrubber/blob/main/src/Repositories/RegexCollection.php).

#### AI & payment provider credentials

| Pattern | Detects |
|---------|---------|
| `RegexCollection::$OPENAI_API_KEY` | OpenAI keys — `sk-proj-`, `sk-svcacct-`, `sk-admin-` and legacy `sk-` |
| `RegexCollection::$ANTHROPIC_API_KEY` | Anthropic keys — `sk-ant-api03-`, `sk-ant-admin01-` |
| `RegexCollection::$STRIPE_SECRET_KEY` | Stripe secret (`sk_live_`/`sk_test_`), restricted (`rk_live_`/`rk_test_`) and webhook signing (`whsec_`) keys |
| `RegexCollection::$GITHUB_PERSONAL_ACCESS_TOKEN` | GitHub tokens — `ghp_`, `gho_`, `ghu_`, `ghs_`, `ghr_` and fine-grained `github_pat_` |

> OpenAI and Stripe both use an `sk` prefix. They are told apart by the delimiter that
> follows it — OpenAI uses a hyphen (`sk-`), Stripe an underscore (`sk_`) — so a key
> from one provider is never matched by the other's pattern.

### PII Detection with Partial Masking

The following patterns use contextual replacement values for improved readability instead of the generic `**redacted**`:

| Pattern | Detects | Masked Output |
|---------|---------|---------------|
| `RegexCollection::$SOCIAL_SECURITY_NUMBER` | US Social Security Numbers | `***-**-****` |
| `RegexCollection::$PHONE_NUMBER` | Phone numbers (US/International) | `(***) ***-****` |
| `RegexCollection::$IP_ADDRESS_V4` | IPv4 addresses | `***.***.***.***` |
| `RegexCollection::$IP_ADDRESS_V6` | IPv6 addresses | `****:****:****:...` |
| `RegexCollection::$IBAN` | International Bank Account Numbers | `********************` |

```php
Scrubber::processMessage('SSN: 123-45-6789, Phone: (555) 123-4567');
// "SSN: ***-**-****, Phone: (***) ***-****"

Scrubber::processMessage('Server IP: 192.168.1.1');
// "Server IP: ***.***.***.***"
```

Every pattern is matched against the original text, and tried again beside what was found, so a credential glued to another is usually redacted too (not when `_` joins them, which patterns take for part of the word). The order patterns load in doesn't matter: a match is redacted in full even when another pattern matches part of it, such as an IP address inside a database URL that is also a loaded secret. Where matches from patterns with different replacement values overlap, the whole overlapping text gets the default `redaction` marker. A secret that overlaps itself (`abcabc` in `abcabcabc`) is redacted as one span covering every occurrence; occurrences that only touch each other get a marker each.

Replacement values are inserted exactly as written; `$1` or `\1` is not treated as a backreference. A custom class that used a backreference for partial masking (keeping the last four digits, say) now writes the token itself to the log, and `scrubber:validate` marks it `WARN`. No bundled pattern uses one.

### Opting Into Custom Extended Classes

> To create custom scrubbers, see the [Extending the Scrubber](#extending-the-scrubber) section.

The `regex_loader` array takes strings, not objects. To opt in to specific custom extended regex classes, define the
class name as a string.

For example if I have a custom extended class as such:

```php
<?php

namespace App\Scrubber\RegexCollection;

use YorCreative\Scrubber\Interfaces\RegexCollectionInterface;

class TestRegex implements RegexCollectionInterface
{
    public function getPattern(): string
    {
        /**
         * @note return a regex pattern to detect a specific piece of sensitive data.
         */
        return '(?<=basic) [a-zA-Z0-9=:\\+\/-]{5,100}';
    }

    public function getTestableString(): string
    {
        /**
         * @note return a string that can be used to verify the regex pattern provided.
         */
        return 'basic f9Iu+YwMiJEsQu/vBHlbUNZRkN/ihdB1sNTU';
    }
    
    public function getReplacementValue(): string
    {
        
        /**
         * @note return a string that replaces the regex pattern provided.
         */
        return config('scrubber.redaction');
    }

    public function isSecret(): bool
    {
        return false;
    }
}
```

The `regex_loader` array should be defined as such:

```php
 'regex_loader' => [
        RegexCollection::$GOOGLE_API,
        RegexCollection::$AUTHORIZATION_BEARER,
        RegexCollection::$CREDIT_CARD_AMERICAN_EXPRESS,
        RegexCollection::$CREDIT_CARD_DISCOVER,
        RegexCollection::$CREDIT_CARD_VISA,
        RegexCollection::$JSON_WEB_TOKEN,
        'TestRegex'
    ],
```
### RegexCollection & Defining Opt-out

When using wildcard loading (`'regex_loader' => ['*']`), you can exclude specific regex patterns using the `exclude_regex` configuration. This allows you to load all patterns except those explicitly excluded.

```php
'exclude_regex' => [
    // Exclude by base class name
    'GoogleApi',
    
    // Exclude by fully qualified class name
    'YorCreative\Scrubber\RegexCollection\EmailAddress',
    
    // Exclude using RegexCollection constant
    RegexCollection::$HEROKU_API_KEY,
    
    // Exclude from custom namespace
    'App\Scrubber\RegexCollection\HerokuApiKey'
],
```

The exclude_regex configuration supports multiple formats for excluding patterns:
- Base class names (e.g., 'GoogleApi')
- Fully qualified class names
- RegexCollection constants
- Custom namespace classes

This is particularly useful when you want to use most patterns but need to exclude a few specific ones from your scrubbing process.

## Config Loader Filtering

The `config_loader` scrubs config values matching key patterns (e.g., `*password`, `*token`). Two additional options give you control over which values get scrubbed.

### Minimum Length

By default, config values shorter than 4 characters are ignored. This prevents overly aggressive scrubbing when packages use short default values (e.g., Livewire's `release_token` defaults to `'a'`, which would cause every letter "a" in your logs to be redacted).

```php
// Default: ignore values shorter than 4 characters
'config_loader_min_length' => 4,

// Set to 0 to disable the minimum length filter
'config_loader_min_length' => 0,
```

Non-string config values (booleans, integers, etc.) are always excluded regardless of this setting.

### Key Exclusions

Certain config keys may match broad loader patterns but should not be treated as sensitive values. The `config_loader_exclusions` option allows you to bypass scrubbing for specific keys or key prefixes using wildcard patterns:

```php
'config_loader_exclusions' => [
    // Exclude a specific key
    'livewire.release_token',

    // Exclude all keys under a namespace
    'livewire.*',
],
```

The shipped config excludes `cache.stores.session.key`, which Laravel 13 sets to `_cache`: not a secret, but it matches `*key`, so names such as `flush_cache` would be redacted. Add it if you published the config before 3.11.

## About the Scrubber

This package provides the ability to pull in secrets from external sources. Providing the ability to detect information
leakage, and sanitize secrets without needing an exact regex pattern to detect it.

### Encryption

For enhanced application security, all secrets pulled, from any provider, are encrypted and only decrypted to run the
detection. You can see this in
action in [`ScrubberService::resolvePattern()`](https://github.com/YorCreative/Laravel-Scrubber/blob/main/src/Services/ScrubberService.php).

### Pattern Failures

A pattern can fail to run: the regex is invalid, it hits PHP's PCRE backtrack or recursion limit, a secret can no longer be decrypted (for example after an `APP_KEY` rotation), or a custom class's `getReplacementValue()` throws. When that happens, the scrubber fails closed: the whole affected value (a message, one array value or one array key) is replaced with the redaction marker rather than passed through, and no statistics or events are recorded for it. `Scrubber::test()` reports it as matched, with the marker as the result. It also writes a line to PHP's `error_log`, at most once an hour per failing pattern, naming the pattern and the PCRE error or the exception class. A pattern is named by its collection key, with control characters replaced by `?`; a secret is named `secret #N`, its position among the loaded secrets, because its key holds its JSON field names. That number stays the same only while the providers return their secrets in the same order. The report timer persists across requests and jobs in a long-lived worker (`queue:work`, Horizon, Octane); it is not reset with the statistics. PHP-FPM resets userland static state between requests even when it reuses the worker process, so each request starts with a fresh timer. The line never includes the pattern (for a secret, that would be its plaintext), an exception message, or the content.

An error inside the scrubber itself while it scrubs an array value or key (a bug, not a pattern) fails closed the same way, and is reported to `error_log` with the exception class only, on the same once-an-hour cadence.

Logs stay safe, but they lose detail until the pattern is fixed. Run `php artisan scrubber:validate` to find invalid patterns (see [Validating Regex Patterns](#validating-regex-patterns)).

### Secret Manager Providers

Laravel Scrubber supports pulling secrets from multiple external secret management services. This allows you to detect and sanitize secrets without needing exact regex patterns - if a value matches a secret from your vault, it gets scrubbed.

To enable secret managers, set `secret_manager.enabled` to `true` in your config and enable one or more providers.

Each loaded secret is stored in `RegexRepository::getRegexCollection()` under the key `secret::{name}`. A name that appears more than once (the same name from two providers, or a GitLab key in several environment scopes) gets a numbered suffix, `secret::{name}#2`, `#3` and so on, so a secret never replaces another secret or a built-in pattern.

#### Failure Handling

`secret_manager.continue_on_failure` decides what happens when a provider or an individual key can't be loaded:

- `true` (default): the failing item is skipped, everything around it still loads, and a warning is logged. An item is a provider, a configured key, a secret found by wildcard discovery, a listing row, a Vault directory, or an entry a provider returns. An enabled provider name that is not registered (a typo in `providers`) is warned about and skipped.
- `false`: the first failure throws `YorCreative\Scrubber\Exceptions\SecretProviderException`, and no secrets are used until loading succeeds; an enabled provider that is not registered is a failure too. Secrets load the first time the scrubber is used, so the exception surfaces there, which may be inside a log call. After a failure, the scrubber keeps throwing for `secret_manager.retry_after` seconds (default 30) without calling the providers again, so an outage doesn't turn every log call in a process into a provider request. While it lasts, every log call in the application throws, and nothing is logged: a web request that logs fails. Laravel reports an exception by logging it, which throws again, so the failure is also written to PHP's `error_log`, at most once a minute in a long-lived process and once per request under PHP-FPM. A `queue:work` or Octane worker can exit on it, and the process that replaces it asks the providers again, so run workers under a supervisor that restarts them with a delay. Choose this mode only if stopping is better than logging without those secrets. The exception thrown during that window reads `Scrubber: secrets failed to load {n}s ago ({reason}); the provider is retried after {m}s`, and its `getPrevious()` is the original failure's diagnostic, rebuilt for the current call from the provider, subject and category stored when it failed. The original exception object, whose stack trace holds the arguments of the request it was raised in, is never kept. The timer spans requests and jobs in a long-lived worker (`queue:work`, Horizon, Octane), and is not reset with the statistics. PHP-FPM resets it between requests, so the next request can attempt loading again even if it uses the same worker process. `0` retries on every use.

Warnings and exception messages share one shape:

```
Scrubber: failed to {load|retrieve|list|read} {secrets | secret 'name' | directory 'path/' | entry N | row N} from provider {key}: {category}
```

The provider is named by its key in `providers`. The category is a fixed phrase (such as `provider is not registered`, `authentication not configured`, `project not configured`, `invalid encryption key`, `invalid secret metadata`, `unexpected response`, `invalid JSON response`) or the class of the exception behind the failure with its HTTP status, such as `GuzzleHttp\Exception\ClientException (HTTP 403)`; never an exception message, a response body or a raw provider row. Names have control characters replaced with `?` and are cut at 100 characters. A listing row or returned entry that has no usable name is identified by its position (`entry 3`).

In continue mode, discovery can be incomplete, and the warning is the only sign: a Vault directory that cannot be listed (its secrets are not loaded; the directory is never read as a secret), a GitLab page after the first that fails, or a next-page link without a query, and a listing row with no usable name or a read with an unusable answer are all skipped with a warning. A listed secret with nothing to read is not a failure and is skipped quietly in both modes: a deleted Vault KV v2 version, a disabled Azure secret, or a Google secret whose latest version is missing, disabled or destroyed. (Named in `keys`, it is a failure: `no current version`, or HTTP 403 from Azure.) An empty Vault engine answers a listing with 404, like a wrong `engine` or `path`, so it is reported as a failure. Secrets are loaded again for every request and job, so the same warning is logged at most once an hour per process: a long-lived worker (`queue:work`, Horizon, Octane) does not repeat it for every job, while PHP-FPM, which starts each request afresh, logs it for each request that uses the scrubber. A provider that hangs is waited for each time too: a request to it gives up after 30 seconds (10 to connect), and there is no waiting period between tries in this mode. Check the warnings, or use strict mode, if a missing secret matters more than a log line.

Structured secret values and Vault directory discovery have a depth limit of 10. In continue mode, a depth warning names the secret (or Vault directory) and the limit, and values within the limit are kept. The JSON field path below the secret is deliberately left out: field names are arbitrary, possibly sensitive text. In strict mode, a `SecretDepthLimitException` (a `SecretProviderException`) carries the same diagnostic, with the provider, through the loader; during backoff it is rebuilt from its stored metadata for the current call, never reused.

Anything logged while secrets are loading is logged before the scrubber knows them. The package's own warnings are held until loading finishes and then logged, scrubbed with every secret that loaded. Warnings from a build that fails, in strict mode or because a later loader failed, are dropped: there is no complete repository to scrub them with, and the exception reports the failure. Any other record logged during loading, for example by an HTTP client or an event listener, has every value replaced with the redaction marker.

#### Short Values

A secret is redacted wherever its text appears, so a short one such as `0`, `1`, or `dev` may also mask parts of unrelated log messages. `secret_manager.min_length` defaults to `0`, including for installations with an older published config. That keeps short secrets such as `"0"` eligible for redaction. It applies to every field of a JSON or Vault secret too, whether the secret is listed in `keys` or found by `*`: with `{"password": "...", "pool": 1}` loaded, `Order 1012` is logged as `Order **redacted**0**redacted**2`. Set a positive minimum to exclude shorter values. This setting is independent of `config_loader_min_length`.

```php
'secret_manager' => [
    'min_length' => 4, // opt in to skipping secrets shorter than four characters
],
```

- Length is counted with PHP's `mb_strlen()`, in UTF-8 characters, so `äöü` is 3. A binary value can count as fewer characters than it has bytes. For example, six bytes formed by repeating `\xE4\xB8` three times count as three characters, so a minimum of four skips that value.
- Empty and blank values are never loaded, whatever `min_length` is. Blank means only spaces, tabs, newlines, carriage returns, vertical tabs and NUL bytes (the characters PHP's `trim()` removes); a value of other whitespace, such as a non-breaking space, is not blank and is measured like any other.
- Newlines at the end of a value, as `echo` or a file leaves them, are ignored: the value is matched, and measured, without them.
- The limit applies to each loaded value: each field of a structured secret, and the whole document kept for a JSON secret (see [JSON Secret Values](#json-secret-values)).

#### GitLab CI/CD Variables

Pull secrets from GitLab project variables.

```php
'gitlab' => [
    'enabled' => true,
    'project_id' => env('GITLAB_PROJECT_ID'),
    'token' => env('GITLAB_TOKEN'),
    'host' => 'https://gitlab.com', // Or your self-hosted GitLab URL
    'keys' => ['*'], // Or specific variable names: ['DB_PASSWORD', 'API_KEY']
],
```

See GitLab's documentation on [adding project variables](https://docs.gitlab.com/ee/ci/variables/#add-a-cicd-variable-to-a-project).

- `project_id` can be the numeric ID or the project path (`group/project`); it is URL-encoded once, so an already-encoded path also works.
- The variable list is read 100 per page, following GitLab's `Link` header to the last page (at most 200 pages). Only the link's query is used: every page is requested from `host`, whatever scheme, host or port the link names.
- An explicit `keys` list makes one request per key to GitLab's single-variable endpoint. A key defined in several environment scopes needs its scope, `'DB_PASSWORD?filter[environment_scope]=production'`; to load every scope, use `['*']`. An unavailable key follows `continue_on_failure`.
- A variable without a value is skipped.

#### AWS Secrets Manager

Pull secrets from AWS Secrets Manager. Requires the AWS SDK.

```bash
composer require aws/aws-sdk-php
```

```php
'aws' => [
    'enabled' => true,
    'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    'version' => 'latest',
    'credentials' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
    ],
    'keys' => ['*'], // Or specific secret names/ARNs
],
```

The AWS SDK automatically uses the default credential chain (environment variables, IAM roles, ECS task roles, etc.) when credentials are not explicitly provided.

A binary secret (`SecretBinary`) is used as the SDK returns it. Earlier releases decoded it from Base64 a second time, which corrupted binary values that happened to look like Base64. A listed secret is read by its `Name`, or by its `ARN` when the name is missing or empty.

#### HashiCorp Vault

Pull secrets from HashiCorp Vault using REST API. No additional dependencies required.

```php
'vault' => [
    'enabled' => true,
    'host' => env('VAULT_ADDR', 'http://127.0.0.1:8200'),
    'token' => env('VAULT_TOKEN'),
    'namespace' => env('VAULT_NAMESPACE'), // Enterprise feature (optional)
    'engine' => env('VAULT_ENGINE', 'secret'), // KV engine mount path
    'path' => env('VAULT_PATH', ''), // Base path within the engine
    'version' => env('VAULT_KV_VERSION', 2), // KV engine version (1 or 2)
    'keys' => ['*'], // Or specific secret paths
],
```

A missing token is reported as `authentication not configured`. An empty one (`VAULT_TOKEN=`) is sent as it is, for a Vault Proxy that adds its own.

With `'*'`, directories are listed up to 10 levels deep. Anything below that is not loaded and follows `continue_on_failure`: in strict mode loading fails; otherwise a warning names the Vault directory. A directory whose listing fails is handled the same way (`failed to list directory 'app/'`): its secrets are not loaded, and the directory is not read back as a secret.

Vault returns each secret's fields already decoded, so each string or number field becomes a pattern, but there is no pattern for the secret's original JSON text. A secret with no string or number field loads nothing.

#### Azure Key Vault

Pull secrets from Azure Key Vault using REST API. No additional dependencies required.

```php
'azure' => [
    'enabled' => true,
    'vault_url' => env('AZURE_VAULT_URL'), // https://my-vault.vault.azure.net
    // Authentication options (in order of precedence):
    // Option 1: Direct access token
    'access_token' => env('AZURE_VAULT_ACCESS_TOKEN'),
    // Option 2: Client credentials (service principal)
    'tenant_id' => env('AZURE_TENANT_ID'),
    'client_id' => env('AZURE_CLIENT_ID'),
    'client_secret' => env('AZURE_CLIENT_SECRET'),
    'keys' => ['*'], // Or specific secret names
],
```

**Authentication methods** (in order of precedence):
1. **Direct access token** - For testing or short-lived tokens
2. **Managed Identity** - Auto-detected when running in Azure (App Service, Functions, VMs)
3. **Client credentials** - Service principal with tenant_id, client_id, client_secret

#### Google Cloud Secret Manager

Pull secrets from Google Cloud Secret Manager using REST API. No additional dependencies required.

```php
'google' => [
    'enabled' => true,
    'project_id' => env('GOOGLE_CLOUD_PROJECT'),
    'access_token' => env('GOOGLE_SECRET_MANAGER_TOKEN'), // Optional
    'keys' => ['*'], // Or specific secret names
],
```

**Authentication methods** (in order of precedence):
1. **Direct access token** - For testing or when running outside GCP
2. **Application Default Credentials** - Auto-detected when running in GCP (Compute Engine, Cloud Run, GKE, Cloud Functions)

When running on GCP, leave `access_token` empty to use ADC automatically.

#### JSON Secret Values

All providers support JSON-formatted secret values. For GitLab, AWS, Azure and Google, the original JSON text is kept as a pattern alongside its flattened leaves, so logging the original encoded secret is also covered, including a document with no string or number leaf (`{"enabled":true}`). An empty `{}` or `[]` loads nothing. Vault is the exception: see [HashiCorp Vault](#hashicorp-vault). Nested values are automatically flattened the same way whether the secret is selected with `*` or listed in `keys`:

```json
// Secret named "database-config" with value:
{
  "host": "db.example.com",
  "credentials": {
    "username": "admin",
    "password": "secret123"
  }
}
```

This creates a pattern for the original JSON value, plus three leaf patterns:
- `database-config.host` → `db.example.com`
- `database-config.credentials.username` → `admin`
- `database-config.credentials.password` → `secret123`

Booleans and nulls are not leaves. Integers too large for PHP keep their exact digits. (Vault's KV v2 engine rounds integers above 2^53 when it stores them; store those as strings.) A JSON escape (`\u00e9`, `\/`) is redacted in its decoded form by the leaf pattern and in its escaped form by the original-text pattern. Each pattern is subject to `min_length`.

Flattening goes up to 10 levels deep. Values nested deeper are not loaded and follow `continue_on_failure`: in strict mode loading fails; otherwise a warning names the secret, and every shallower value and the original JSON value are still scrubbed. A deeper value logged on its own is not.

If the JSON exceeds PHP's decoder depth limit (512), strict mode also fails, with a diagnostic that names that limit and says the value could not be decoded. In continue mode, a warning says the same, and the original JSON value is kept for redaction, but none of its individual fields can be extracted.

## Extending the Scrubber

Creating new Scrubber Detection Classes

```bash
php artisan make:regex-class {name}
```

This command will create a stubbed out class in `App\Scrubber\RegexCollection`. The Scrubber package will autoload
everything from the `App\Scrubber\RegexCollection` folder with the wildcard value on the `regex_loader` array in the
scrubber config file. You will need to provide a `Regex Pattern` and a `Testable String` for the class and you may also provide a `Replacement Value` if you want to replace the detected value with something other than the default value in the config file.

### Validating Regex Patterns

After creating or modifying regex classes, you can verify that every loaded pattern correctly matches its own testable string:

```bash
php artisan scrubber:validate
```

The command tests each pattern against the string returned by `getTestableString()` and prints a results table. Secrets use the same literal, case-insensitive matching as runtime redaction, so large secret values do not need to compile as regexes:

```
+---------------------------+--------+---------+
| Pattern                   | Status | Message |
+---------------------------+--------+---------+
| json_web_token            | PASS   |         |
| email_address             | PASS   |         |
| social_security_number    | PASS   |         |
+---------------------------+--------+---------+
Results: 3 passed, 0 failed, 3 total.
```

Each row has one of these statuses:

- `PASS`: the pattern has at least one non-empty match in its testable string. A pattern that can only match the empty string fails.
- `WARN`: it matches, but its replacement value contains a backreference token (`$1`, `\1`, `${1}`). Replacement values are inserted literally, so the token would appear in the log as written.
- `FAIL`: no non-empty match.
- `ERROR`: the pattern could not run. A PCRE error is shown; any other exception is shown as `Pattern could not be checked (<class>)`, never its message.

Rows are labelled as the `error_log` reports label them: by collection key, or `secret #N` for a secret (see [Pattern Failures](#pattern-failures)). Every row is checked, and the summary line is printed after the table. With no patterns loaded, the command prints `No regex patterns loaded.` instead and exits with status 0.

The command exits with status 0 when every row is `PASS` or `WARN`, or when no patterns are loaded, and with status 1 when any row is `FAIL` or `ERROR`, making it suitable for CI pipelines. In strict secret mode, a secret provider failure makes the command fail with that exception before any row is printed.

## Testing

```bash
composer test
```

## Credits

- [Yorda](https://github.com/yordadev)
- [Magentron](https://github.com/Magentron)
- [Whizboy-Arnold](https://github.com/Whizboy-Arnold)
- [majchrosoft](https://github.com/majchrosoft)
- [Lucaxue](https://github.com/lucaxue)
- [AlexGodbehere](https://github.com/AlexGodbehere)
- [JorgeAnzola](https://github.com/JorgeAnzola)
- [Haddowg](https://github.com/haddowg)
- [LorenzoSapora](https://github.com/LorenzoSapora)
- [All Contributors](../../contributors)

