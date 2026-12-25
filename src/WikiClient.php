<?php

namespace Ludoistic\WikiImport;

/**
 * Reads a wiki through its public MediaWiki API.
 */
class WikiClient
{
    private const ATTEMPTS = 3;

    private string $wikiUrl;

    /** @var callable(int): void */
    private $sleep;

    private ?string $apiUrl = null;

    /** @var array<string, mixed> */
    private array $siteInfo = [];

    public function __construct(string $wikiUrl, ?callable $sleep = null)
    {
        $this->wikiUrl = untrailingslashit($wikiUrl);
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** @return array<string, mixed> */
    public function siteInfo(): array
    {
        if ($this->apiUrl !== null) {
            return $this->siteInfo;
        }

        $query = ['action' => 'query', 'meta' => 'siteinfo', 'siprop' => 'general|statistics'];
        $problems = [];

        foreach (['/w/api.php', '/api.php'] as $path) {
            try {
                $response = $this->request($this->wikiUrl.$path, $query);
            } catch (WikiException $exception) {
                $problems[] = $exception->getMessage();

                continue;
            }
            if (isset($response['query']['general'])) {
                $this->apiUrl = $this->wikiUrl.$path;

                return $this->siteInfo = $response['query'];
            }
        }

        throw new WikiException("No MediaWiki API found at {$this->wikiUrl}. ".implode(' ', $problems));
    }

    /** @return list<array{id: int, title: string}> */
    public function pages(): array
    {
        $pages = $this->query('allpages', ['list' => 'allpages', 'apnamespace' => 0, 'apfilterredir' => 'nonredirects', 'aplimit' => 'max']);

        return array_map(static fn (array $page): array => ['id' => $page['pageid'], 'title' => $page['title']], $pages);
    }

    /** @return array<string, array{to: string, fragment: string}> */
    public function redirects(): array
    {
        $list = $this->query('allpages', ['list' => 'allpages', 'apnamespace' => 0, 'apfilterredir' => 'redirects', 'aplimit' => 'max']);
        $redirects = [];
        foreach (array_chunk(array_column($list, 'title'), 50) as $titles) {
            foreach ($this->query('redirects', ['titles' => implode('|', $titles), 'redirects' => 1]) as $redirect) {
                $redirects[$redirect['from']] = ['to' => $redirect['to'], 'fragment' => $redirect['tofragment'] ?? ''];
            }
        }

        return $redirects;
    }

    /** @return list<array{name: string, url: string, mime: string, sha1: string}> */
    public function files(): array
    {
        $files = $this->query('allimages', ['list' => 'allimages', 'aiprop' => 'url|mime|sha1', 'ailimit' => 'max']);

        $files = array_values(array_filter($files, static fn (array $file): bool => isset($file['url'])));

        return array_map(static fn (array $file): array => ['name' => $file['name'], 'url' => $file['url'], 'mime' => $file['mime'] ?? '', 'sha1' => $file['sha1'] ?? ''], $files);
    }

    public function render(string $title): string
    {
        $response = $this->api(['action' => 'parse', 'page' => $title, 'prop' => 'text', 'disableeditsection' => 1, 'disabletoc' => 1]);

        return $response['parse']['text'] ?? throw new WikiException("The wiki returned no text for \"$title\".");
    }

    public function source(string $title): ?string
    {
        $response = $this->api(['action' => 'query', 'titles' => $title, 'prop' => 'revisions', 'rvprop' => 'content', 'rvslots' => 'main']);

        return $response['query']['pages'][0]['revisions'][0]['slots']['main']['content'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function query(string $key, array $query): array
    {
        $results = [];
        $continue = [];
        do {
            $response = $this->api(['action' => 'query'] + $query + $continue);
            array_push($results, ...($response['query'][$key] ?? []));
            $continue = $response['continue'] ?? [];
        } while ($continue !== []);

        return $results;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function api(array $query): array
    {
        $this->siteInfo();

        return $this->request((string) $this->apiUrl, $query);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function request(string $apiUrl, array $query): array
    {
        $url = $apiUrl.'?'.http_build_query($query + ['format' => 'json', 'formatversion' => 2]);
        $problem = '';

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                ($this->sleep)($attempt - 1);
            }

            $response = wp_remote_get($url, ['timeout' => 30, 'user-agent' => 'mediawiki-to-wordpress/1.0']);
            if (is_wp_error($response)) {
                $problem = $response->get_error_message();

                continue;
            }

            $status = wp_remote_retrieve_response_code($response);
            if ($status === 429 || $status >= 500) {
                $problem = "HTTP $status";

                continue;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);
            if ($status !== 200 || ! is_array($body)) {
                throw new WikiException("$apiUrl did not return JSON (HTTP $status).");
            }
            if (isset($body['error'])) {
                throw new WikiException($body['error']['info'] ?? $body['error']['code']);
            }

            return $body;
        }

        throw new WikiException("$apiUrl failed after ".self::ATTEMPTS." attempts: $problem");
    }
}
