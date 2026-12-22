<?php

namespace YorCreative\Scrubber\Clients;

use YorCreative\Scrubber\Exceptions\SecretProviderException;

/**
 * @method get(string $path)
 */
class GitLabClient extends BaseClient
{
    /**
     * One page of a paginated list: the decoded body, and the absolute URL of
     * the next page when the Link header names one. The caller decides whether
     * that URL may be followed; this client never does.
     *
     * @return array{0: mixed, 1: ?string}
     *
     * @throws SecretProviderException
     */
    public function getPage(string $url): array
    {
        $response = $this->getClient()->get($url);

        $data = json_decode($response->getBody()->getContents(), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new SecretProviderException('Invalid JSON response: '.json_last_error_msg());
        }

        return [$data, self::nextLink($response->getHeader('Link'))];
    }

    /**
     * @param  string[]  $headers
     */
    protected static function nextLink(array $headers): ?string
    {
        foreach ($headers as $header) {
            // <url>; rel="next", <url>; rel="last". A URL may itself hold a
            // comma, so only a comma before the next "<" separates links.
            foreach (preg_split('/,\s*(?=<)/', $header) as $link) {
                if (preg_match('/^\s*<([^>]*)>(.*)$/s', $link, $matches) !== 1) {
                    continue;
                }

                if (preg_match('/;\s*rel\s*=\s*"?([^";]*)"?/i', $matches[2], $rel) !== 1) {
                    continue;
                }

                if (in_array('next', preg_split('/\s+/', strtolower(trim($rel[1]))), true)) {
                    return $matches[1];
                }
            }
        }

        return null;
    }
}
