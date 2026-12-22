<?php

namespace YorCreative\Scrubber\SecretManager\Providers;

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use YorCreative\Scrubber\Clients\GitLabClient;
use YorCreative\Scrubber\Exceptions\SecretProviderException;
use YorCreative\Scrubber\SecretManager\Secret;
use YorCreative\Scrubber\SecretManager\SecretValueExtractor;
use YorCreative\Scrubber\Services\SecretService;

class Gitlab implements SecretProviderInterface
{
    protected const PER_PAGE = 100;

    /**
     * Pages followed before giving up: far beyond GitLab's variable limit,
     * and a bound on a server that never stops linking onward.
     */
    protected const MAX_PAGES = 200;

    /**
     * The category for a response the client could not decode.
     */
    protected const INVALID_JSON = 'invalid JSON response';

    public static string $VARIABLES = '/api/v4/projects/{id}/variables';

    public static string $VARIABLE = '/api/v4/projects/{id}/variables/{key}';

    /**
     * @deprecated Returns the raw value as one secret, without flattening JSON;
     *             use getSecretsForKey().
     *
     * @throws GuzzleException
     */
    public static function getSpecificSecret(string $key): Secret
    {
        $secret = self::retrieve(self::variablePath($key));

        return new Secret($key, $secret['value']);
    }

    /**
     * Read one configured variable and flatten its value the same way as
     * wildcard discovery. A variable with no readable value yields nothing.
     * The key may name an environment scope, as GitLab's API takes it:
     * KEY?filter[environment_scope]=production.
     *
     * @throws SecretProviderException when the variable cannot be read
     */
    public static function getSecretsForKey(string $key): Collection
    {
        $variable = self::retrieve(self::variablePath($key));

        if (($variable['key'] ?? null) !== explode('?', $key, 2)[0]) {
            throw SecretProviderException::failure('gitlab', 'unexpected response', SecretProviderException::secret($key), 'retrieve');
        }

        return self::secretsFromVariable($key, $variable['value'] ?? null);
    }

    protected static function variablePath(string $key): string
    {
        // A variable's key holds letters, digits and "_" only, so whatever
        // follows a "?" is a query.
        [$name, $query] = explode('?', $key, 2) + [1 => null];

        return str_replace(
            '{key}',
            self::encodeSegment($name),
            str_replace('{id}', self::projectSegment(), self::$VARIABLE)
        ).($query === null ? '' : '?'.$query);
    }

    /**
     * The project as GitLab's URLs take it: a numeric ID, or a path such as
     * group/project with its slashes encoded. A path that is already encoded
     * stays as it is.
     */
    protected static function projectSegment(): string
    {
        return self::encodeSegment((string) Config::get('scrubber.secret_manager.providers.gitlab.project_id'));
    }

    protected static function encodeSegment(string $segment): string
    {
        return rawurlencode(rawurldecode($segment));
    }

    protected static function secretsFromVariable(string $key, mixed $value): Collection
    {
        // An empty or withheld value has nothing to scrub.
        if (! is_string($value) || $value === '') {
            return new Collection;
        }

        return SecretValueExtractor::fromValue($key, $value);
    }

    /**
     * @throws SecretProviderException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public static function retrieve(string $path): array
    {
        try {
            return app(GitLabClient::class)->get($path);
        } catch (SecretProviderException $e) {
            throw self::clientFailure($e);
        } catch (Exception $e) {
            // The class only: it tells an expired token (ClientException) from
            // a network failure (ConnectException), and carries no response.
            throw SecretProviderException::fromThrowable('gitlab', $e, action: 'retrieve');
        }
    }

    /**
     * The client raises its own exception only for a body that is not JSON.
     * Its message is not reported: a fixed category, never client text, may
     * be kept. One that is already a safe diagnostic says why there is no
     * client.
     */
    private static function clientFailure(SecretProviderException $failure): SecretProviderException
    {
        return $failure->isDescribed()
            ? $failure
            : SecretProviderException::failure('gitlab', self::INVALID_JSON, action: 'retrieve');
    }

    /**
     * @throws SecretProviderException
     */
    public static function getAllSecrets(): Collection
    {
        $secretCollection = new Collection;

        self::eachVariable(function (string $key, mixed $value) use ($secretCollection) {
            $secretCollection->push(...self::secretsFromVariable($key, $value)->all());
        });

        return $secretCollection;
    }

    /**
     * Visit every well-formed variable of the project, following the Link
     * header's rel="next" through the last page. Every environment scope of a
     * key is visited, so a key repeated across pages or scopes is not lost.
     *
     * A failure reading the first page always throws. After that, in strict
     * mode a failed page or a malformed row throws; otherwise it is warned
     * about, with no upstream text, and what was read so far is kept.
     *
     * @param  callable(string, mixed): void  $visit
     *
     * @throws SecretProviderException
     */
    protected static function eachVariable(callable $visit): void
    {
        $path = str_replace('{id}', self::projectSegment(), self::$VARIABLES);
        $url = $path.'?per_page='.self::PER_PAGE;
        $seen = [];

        for ($page = 1; ; $page++) {
            try {
                $seen[$url] = true;
                [$rows, $next] = self::retrievePage($url);
            } catch (SecretProviderException $e) {
                if ($page === 1) {
                    throw $e;
                }

                SecretService::failOrWarn($e);

                return;
            }

            foreach ($rows as $index => $row) {
                if (! is_array($row) || ! is_string($row['key'] ?? null) || $row['key'] === '') {
                    // Which row, never what it held.
                    SecretService::failOrWarn(SecretProviderException::failure('gitlab', 'invalid variable', SecretProviderException::row(($page - 1) * self::PER_PAGE + $index + 1), 'read'));

                    continue;
                }

                $visit($row['key'], $row['value'] ?? null);
            }

            if ($next === null) {
                return;
            }

            // Only the link's query is used, on the path already requested. The
            // link names the host GitLab believes it has, which behind a proxy
            // or an http/https redirect is not the configured one, and the
            // token must not follow it anywhere else.
            $query = parse_url($next, PHP_URL_QUERY);
            $url = $path.'?'.$query;

            // The page's rows are kept either way; only the walk stops.
            $refusal = match (true) {
                ! is_string($query) || $query === '' => 'invalid next page link',
                isset($seen[$url]), $page >= self::MAX_PAGES => 'stopped following pages',
                default => null,
            };

            if ($refusal !== null) {
                SecretService::failOrWarn(SecretProviderException::failure('gitlab', $refusal, action: 'retrieve'));

                return;
            }
        }
    }

    /**
     * @return array{0: array<int, mixed>, 1: ?string}
     *
     * @throws SecretProviderException
     */
    protected static function retrievePage(string $url): array
    {
        try {
            [$rows, $next] = app(GitLabClient::class)->getPage($url);
        } catch (SecretProviderException $e) {
            throw self::clientFailure($e);
        } catch (\Throwable $e) {
            throw SecretProviderException::fromThrowable('gitlab', $e, action: 'retrieve');
        }

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw SecretProviderException::failure('gitlab', 'unexpected response', action: 'retrieve');
        }

        return [$rows, $next];
    }
}
