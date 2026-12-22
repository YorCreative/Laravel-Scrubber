<?php

namespace YorCreative\Scrubber\Tests\Unit\SecretManager\Providers;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\RequestInterface;
use YorCreative\Scrubber\Clients\GitLabClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\Repositories\RegexRepository;
use YorCreative\Scrubber\Scrubber;
use YorCreative\Scrubber\SecretManager\Providers\Gitlab;
use YorCreative\Scrubber\SecretManager\SecretManager;
use YorCreative\Scrubber\Services\SecretService;
use YorCreative\Scrubber\Strategies\RegexLoader\RegexLoaderStrategy;
use YorCreative\Scrubber\Tests\TestCase;

#[Group('Gitlab')]
#[Group('Unit')]
class GitlabTest extends TestCase
{
    protected const HOST = 'https://gitlab.example.com';

    /** @var array<int, array{request: RequestInterface}> */
    protected array $history = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('scrubber.secret_manager.enabled', true);
        config()->set('scrubber.secret_manager.providers.gitlab.enabled', true);
        config()->set('scrubber.secret_manager.providers.gitlab.host', self::HOST);
        config()->set('scrubber.secret_manager.providers.gitlab.project_id', '42');
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['*']);
        config()->set('scrubber.secret_manager.continue_on_failure', true);
    }

    /**
     * @param  array<int, mixed>|callable  $responses
     */
    protected function fakeGitlab(array|callable $responses): void
    {
        $this->history = [];
        $handler = is_callable($responses) ? $responses : new MockHandler($responses);
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($this->history));

        $this->instance(GitLabClient::class, new GitLabClient(new Client([
            'handler' => $stack,
            'base_uri' => self::HOST,
        ])));
    }

    protected function page(array $rows, ?string $next = null): Response
    {
        return new Response(200, $next === null ? [] : ['Link' => '<'.$next.'>; rel="next"'], json_encode($rows));
    }

    protected function row(string $key, string $value, string $scope = '*'): array
    {
        return ['key' => $key, 'value' => $value, 'environment_scope' => $scope];
    }

    protected function requestedUris(): array
    {
        return array_map(fn ($entry) => (string) $entry['request']->getUri(), $this->history);
    }

    protected function scrub(string $text): string
    {
        app()->forgetInstance(RegexRepository::class);
        app()->forgetInstance(RegexLoaderStrategy::class);

        return Scrubber::processMessage($text);
    }

    public function test_it_follows_next_links_with_100_per_page(): void
    {
        $next = self::HOST.'/api/v4/projects/42/variables?page=2&per_page=100';
        $this->fakeGitlab([
            $this->page([$this->row('FIRST', 'first-page-value')], $next),
            $this->page([$this->row('LAST', 'last-page-value')]),
        ]);

        $secrets = Gitlab::getAllSecrets();

        $this->assertSame(['FIRST', 'LAST'], $secrets->map->getKey()->all());
        $this->assertSame([
            self::HOST.'/api/v4/projects/42/variables?per_page=100',
            $next,
        ], $this->requestedUris());
    }

    public function test_last_page_value_is_redacted_by_the_public_scrubber(): void
    {
        $this->fakeGitlab([
            $this->page([$this->row('FIRST', 'first-page-value')], self::HOST.'/api/v4/projects/42/variables?page=2&per_page=100'),
            $this->page([$this->row('LAST', 'last-page-value')]),
        ]);

        $this->assertSame('x **redacted** y **redacted**', $this->scrub('x first-page-value y last-page-value'));
    }

    public function test_an_empty_result_loads_nothing(): void
    {
        $this->fakeGitlab([$this->page([])]);

        $this->assertCount(0, Gitlab::getAllSecrets());
        $this->assertCount(1, $this->history);
    }

    public function test_duplicate_names_across_pages_keep_every_value(): void
    {
        $this->fakeGitlab([
            $this->page([$this->row('DB_PASSWORD', 'production-pass-1', 'production')], self::HOST.'/api/v4/projects/42/variables?page=2&per_page=100'),
            $this->page([$this->row('DB_PASSWORD', 'staging-pass-2', 'staging')]),
        ]);

        $this->assertSame('**redacted** **redacted**', $this->scrub('production-pass-1 staging-pass-2'));
    }

    public function test_the_next_link_is_found_among_several_relations(): void
    {
        $next = self::HOST.'/api/v4/projects/42/variables?page=2&per_page=100';
        $this->fakeGitlab([
            new Response(200, ['Link' => '<'.self::HOST.'/x?page=1>; rel="first", <'.$next.'>; rel="next", <'.self::HOST.'/x?page=2>; rel="last"'], json_encode([$this->row('A', 'value-a-1')])),
            $this->page([$this->row('B', 'value-b-2')]),
        ]);

        $this->assertCount(2, Gitlab::getAllSecrets());
        $this->assertSame($next, $this->requestedUris()[1]);
    }

    public function test_a_next_link_containing_a_comma_is_followed(): void
    {
        // A comma is legal in a URL; only a comma before the next "<" separates links.
        $next = self::HOST.'/api/v4/projects/42/variables?page=2&per_page=100&scopes=a,b';
        $this->fakeGitlab([
            new Response(200, ['Link' => '<'.self::HOST.'/x?page=1&scopes=a,b>; rel="first", <'.$next.'>; rel="next",<'.self::HOST.'/x?page=2>; rel="last"'], json_encode([$this->row('A', 'value-a-1')])),
            $this->page([$this->row('B', 'value-b-2')]),
        ]);

        $this->assertCount(2, Gitlab::getAllSecrets());
        $this->assertSame($next, $this->requestedUris()[1]);
    }

    public function test_a_failure_on_a_later_page_keeps_the_earlier_page_in_continue_mode(): void
    {
        $this->fakeGitlab([
            $this->page([$this->row('FIRST', 'first-page-value')], self::HOST.'/api/v4/projects/42/variables?page=2&per_page=100'),
            new Response(500, [], 'upstream said password=unloaded-secret-47c9'),
        ]);
        Log::shouldReceive('warning')->once()->withArgs(function (string $message) {
            return str_contains($message, 'gitlab')
                && ! str_contains($message, 'unloaded-secret-47c9');
        });

        $secrets = Gitlab::getAllSecrets();

        $this->assertSame(['FIRST'], $secrets->map->getKey()->all());
    }

    public function test_a_failure_on_a_later_page_throws_a_safe_error_in_strict_mode(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->fakeGitlab([
            $this->page([$this->row('FIRST', 'first-page-value')], self::HOST.'/api/v4/projects/42/variables?page=2&per_page=100'),
            new Response(500, [], 'upstream said password=unloaded-secret-47c9'),
        ]);

        try {
            Gitlab::getAllSecrets();
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertStringContainsString('gitlab', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('unloaded-secret-47c9', (string) $e);
        }
    }

    public static function nextUrls(): array
    {
        return [
            'other host' => ['https://evil.example.net/api/v4/projects/42/variables?page=2'],
            'lookalike host' => ['https://gitlab.example.com.evil.net/api/v4/projects/42/variables?page=2'],
            'userinfo host' => ['https://gitlab.example.com@evil.example.net/x?page=2'],
            'scheme downgrade' => ['http://gitlab.example.com/api/v4/projects/42/variables?page=2'],
            'other port' => ['https://gitlab.example.com:8443/api/v4/projects/42/variables?page=2'],
            'path of another host' => ['https://evil.example.net//evil.example.net/steal?page=2'],
            'relative' => ['/api/v4/projects/42/variables?page=2'],
        ];
    }

    /**
     * Only the link's query is used, on the path already requested: a proxy
     * or an http/https mismatch must not lose the later pages, and the token
     * must not reach whatever host the link names.
     */
    #[DataProvider('nextUrls')]
    public function test_the_next_page_is_read_from_the_configured_host_whatever_the_link_names(string $next): void
    {
        $this->fakeGitlab([
            $this->page([$this->row('FIRST', 'first-page-value')], $next),
            $this->page([$this->row('LAST', 'last-page-value')]),
        ]);
        Log::shouldReceive('warning')->never();

        $this->assertSame(['FIRST', 'LAST'], Gitlab::getAllSecrets()->map->getKey()->all());
        $this->assertSame([
            self::HOST.'/api/v4/projects/42/variables?per_page=100',
            self::HOST.'/api/v4/projects/42/variables?page=2',
        ], $this->requestedUris());
    }

    public function test_a_next_link_without_a_query_is_incomplete_discovery(): void
    {
        $responses = fn () => [$this->page([$this->row('FIRST', 'first-page-value')], 'https://evil.example.net/steal')];
        $this->fakeGitlab($responses());
        Log::shouldReceive('warning')->once()->with('Scrubber: failed to retrieve secrets from provider gitlab: invalid next page link');

        $this->assertSame(['FIRST'], Gitlab::getAllSecrets()->map->getKey()->all());
        $this->assertCount(1, $this->history);

        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->fakeGitlab($responses());

        $this->expectExceptionMessage('Scrubber: failed to retrieve secrets from provider gitlab: invalid next page link');

        Gitlab::getAllSecrets();
    }

    public function test_a_next_link_that_repeats_a_page_stops_the_walk(): void
    {
        $self = self::HOST.'/api/v4/projects/42/variables?per_page=100';
        $this->fakeGitlab(fn () => Create::promiseFor($this->page([$this->row('LOOP', 'looping-value-1')], $self)));
        Log::shouldReceive('warning')->once();

        $this->assertCount(1, Gitlab::getAllSecrets());
        $this->assertCount(1, $this->history);
    }

    public static function projectIds(): array
    {
        return [
            'numeric' => ['42', '42'],
            'path' => ['group/project', 'group%2Fproject'],
            'nested path' => ['group/sub/project', 'group%2Fsub%2Fproject'],
            'already encoded' => ['group%2Fproject', 'group%2Fproject'],
        ];
    }

    #[DataProvider('projectIds')]
    public function test_project_ids_are_encoded_once(string $configured, string $expected): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.project_id', $configured);
        $this->fakeGitlab([$this->page([])]);

        Gitlab::getAllSecrets();

        $this->assertSame(self::HOST."/api/v4/projects/{$expected}/variables?per_page=100", $this->requestedUris()[0]);
    }

    public static function invalidRows(): array
    {
        return [
            'missing key' => [['value' => 'bad-row-secret-1']],
            'null key' => [['key' => null, 'value' => 'bad-row-secret-1']],
            'numeric key' => [['key' => 12, 'value' => 'bad-row-secret-1']],
            'empty key' => [['key' => '', 'value' => 'bad-row-secret-1']],
            'array key' => [['key' => ['bad-row-secret-1'], 'value' => 'x']],
            'scalar row' => ['bad-row-secret-1'],
            'null row' => [null],
        ];
    }

    #[DataProvider('invalidRows')]
    public function test_an_invalid_row_is_skipped_between_good_rows_without_reflecting_it(mixed $bad): void
    {
        $this->fakeGitlab([$this->page([
            $this->row('BEFORE', 'before-value-1'),
            $bad,
            $this->row('AFTER', 'after-value-2'),
        ])]);
        Log::shouldReceive('warning')->once()->withArgs(fn (string $m) => str_contains($m, 'gitlab') && ! str_contains($m, 'bad-row-secret-1'));

        $secrets = Gitlab::getAllSecrets();

        $this->assertSame(['BEFORE', 'AFTER'], $secrets->map->getKey()->all());
    }

    #[DataProvider('invalidRows')]
    public function test_an_invalid_row_fails_safely_in_strict_mode(mixed $bad): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->fakeGitlab([$this->page([$this->row('BEFORE', 'before-value-1'), $bad])]);

        try {
            Gitlab::getAllSecrets();
            $this->fail('Expected a SecretProviderException.');
        } catch (SecretProviderException $e) {
            $this->assertStringContainsString('gitlab', $e->getMessage());
            $this->assertStringNotContainsString('bad-row-secret-1', (string) $e);
        }
    }

    public function test_a_page_that_is_not_a_list_of_rows_is_a_failed_read(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        $this->fakeGitlab([new Response(200, [], json_encode(['message' => 'bad-row-secret-1']))]);

        $this->expectException(SecretProviderException::class);

        Gitlab::getAllSecrets();
    }

    public function test_explicit_keys_use_one_request_per_key(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['DB_PASSWORD', 'API_TOKEN']);
        $this->fakeGitlab([
            new Response(200, [], json_encode($this->row('DB_PASSWORD', 'wanted-value-2'))),
            new Response(200, [], json_encode($this->row('API_TOKEN', 'wanted-value-3'))),
        ]);

        $secrets = SecretManager::getSecrets(Gitlab::class);

        $this->assertSame(['DB_PASSWORD', 'API_TOKEN'], $secrets->map->getKey()->all());
        $this->assertSame([
            self::HOST.'/api/v4/projects/42/variables/DB_PASSWORD',
            self::HOST.'/api/v4/projects/42/variables/API_TOKEN',
        ], $this->requestedUris());
    }

    public function test_an_explicit_key_rejects_a_response_for_another_variable(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['DB_PASSWORD']);
        $this->fakeGitlab([new Response(200, [], json_encode($this->row('OTHER', 'other-value-1')))]);

        $this->expectException(SecretProviderException::class);
        $this->expectExceptionMessage('unexpected response');

        SecretManager::getSecrets(Gitlab::class);
    }

    public function test_an_explicit_key_with_no_variable_is_a_failed_read(): void
    {
        config()->set('scrubber.secret_manager.continue_on_failure', false);
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['MISSING']);
        $this->fakeGitlab([new Response(404)]);

        $this->expectException(SecretProviderException::class);

        SecretManager::getSecrets(Gitlab::class);
    }

    public function test_a_missing_explicit_key_warns_and_keeps_the_next_key_in_continue_mode(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['MISSING', 'API_TOKEN']);
        $this->fakeGitlab([
            new Response(404),
            new Response(200, [], json_encode($this->row('API_TOKEN', 'wanted-value-3'))),
        ]);
        Log::shouldReceive('warning')->once()->withArgs(fn (string $m) => str_contains($m, 'MISSING'));

        $this->assertSame(['API_TOKEN'], SecretManager::getSecrets(Gitlab::class)->map->getKey()->all());
    }

    public function test_an_explicit_key_whose_request_fails_is_named_in_the_warning(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['DB_PASSWORD']);
        $this->fakeGitlab([new Response(500, [], 'upstream said password=unloaded-secret-47c9')]);
        $warnings = [];
        Log::shouldReceive('warning')->andReturnUsing(function (string $m) use (&$warnings) {
            $warnings[] = $m;
        });

        $this->assertCount(0, SecretManager::getSecrets(Gitlab::class));
        $this->assertSame(["Scrubber: failed to retrieve secret 'DB_PASSWORD' from provider gitlab: GuzzleHttp\\Exception\\ServerException (HTTP 500)"], $warnings);
    }

    public function test_service_continue_mode_is_unchanged_for_a_failed_first_page(): void
    {
        $this->fakeGitlab([new Response(500)]);
        Log::shouldReceive('warning')->once();

        $this->assertCount(0, SecretService::loadSecrets(collect([Gitlab::class])));
    }

    /**
     * GitLab picks one of a key's environment scopes by a filter in the query.
     */
    public function test_an_explicit_key_can_name_its_environment_scope(): void
    {
        config()->set('scrubber.secret_manager.providers.gitlab.keys', ['DB_PASSWORD?filter[environment_scope]=production']);
        $this->fakeGitlab([new Response(200, [], json_encode($this->row('DB_PASSWORD', 'production-pw', 'production')))]);
        Log::shouldReceive('warning')->never();

        $this->assertSame('pw **redacted**', $this->scrub('pw production-pw'));
        $this->assertSame(
            [self::HOST.'/api/v4/projects/42/variables/DB_PASSWORD?filter%5Benvironment_scope%5D=production'],
            $this->requestedUris()
        );
    }
}
