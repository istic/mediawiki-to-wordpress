<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\WikiClient;
use Ludoistic\WikiImport\WikiException;
use WP_UnitTestCase;

class WikiClientTest extends WP_UnitTestCase
{
    /** @var string[] */
    private array $requested = [];

    /** @var int[] */
    private array $sleeps = [];

    private const SITE = ['query' => ['general' => ['sitename' => 'Test Wiki']]];

    /** @param array<int, array{0: int, 1: mixed}> $responses */
    private function client(array $responses): WikiClient
    {
        add_filter('pre_http_request', function ($pre, $args, $url) use (&$responses) {
            $this->requested[] = $url;
            $this->assertNotEmpty($responses, "Unexpected request: $url");
            [$status, $body] = array_shift($responses);

            return [
                'headers' => [],
                'cookies' => [],
                'filename' => null,
                'response' => ['code' => $status, 'message' => ''],
                'body' => is_string($body) ? $body : wp_json_encode($body),
            ];
        }, 10, 3);

        return new WikiClient('https://wiki.test/', function (int $seconds): void {
            $this->sleeps[] = $seconds;
        });
    }

    public function test_finds_api_path(): void
    {
        $client = $this->client([[404, '<html>'], [200, self::SITE]]);

        $this->assertSame('Test Wiki', $client->siteInfo()['general']['sitename']);
        $this->assertStringStartsWith('https://wiki.test/w/api.php?', $this->requested[0]);
        $this->assertStringStartsWith('https://wiki.test/api.php?', $this->requested[1]);
    }

    public function test_throws_when_no_api_found(): void
    {
        $client = $this->client([[404, ''], [200, '<html>']]);

        $this->expectException(WikiException::class);
        $client->siteInfo();
    }

    public function test_follows_continuation(): void
    {
        $client = $this->client([
            [200, self::SITE],
            [200, ['continue' => ['apcontinue' => 'B', 'continue' => '-||'], 'query' => ['allpages' => [['pageid' => 1, 'title' => 'A']]]]],
            [200, ['query' => ['allpages' => [['pageid' => 2, 'title' => 'B']]]]],
        ]);

        $this->assertSame([['id' => 1, 'title' => 'A'], ['id' => 2, 'title' => 'B']], $client->pages());
        $this->assertStringContainsString('apcontinue=B', $this->requested[2]);
    }

    public function test_response_without_query_is_empty(): void
    {
        $this->assertSame([], $this->client([[200, self::SITE], [200, ['batchcomplete' => true]]])->pages());
    }

    public function test_redirects_are_listed_then_looked_up_in_batches(): void
    {
        $titles = array_map(static fn (int $number): string => "R$number", range(1, 51));
        $client = $this->client([
            [200, self::SITE],
            [200, ['query' => ['allpages' => array_map(static fn (string $title): array => ['pageid' => 1, 'title' => $title], $titles)]]],
            [200, ['query' => ['redirects' => [['from' => 'R1', 'to' => 'B'], ['from' => 'R2', 'to' => 'D', 'tofragment' => 'Some part']]]]],
            [200, ['query' => ['redirects' => [['from' => 'R51', 'to' => 'E']]]]],
        ]);

        $this->assertSame([
            'R1' => ['to' => 'B', 'fragment' => ''],
            'R2' => ['to' => 'D', 'fragment' => 'Some part'],
            'R51' => ['to' => 'E', 'fragment' => ''],
        ], $client->redirects());
        $this->assertStringContainsString('apfilterredir=redirects', $this->requested[1]);
        $this->assertStringContainsString('titles='.rawurlencode(implode('|', array_slice($titles, 0, 50))).'&', $this->requested[2]);
        $this->assertStringContainsString('titles=R51&', $this->requested[3]);
    }

    public function test_files(): void
    {
        $client = $this->client([
            [200, self::SITE],
            [200, ['query' => ['allimages' => [['name' => 'A_b.png', 'url' => 'https://wiki.test/w/images/A_b.png', 'mime' => 'image/png', 'sha1' => 'abc', 'title' => 'x'], ['name' => 'Hidden.png', 'filehidden' => true]]]]],
        ]);

        $this->assertSame([['name' => 'A_b.png', 'url' => 'https://wiki.test/w/images/A_b.png', 'mime' => 'image/png', 'sha1' => 'abc']], $client->files());
    }

    public function test_render_and_source(): void
    {
        $client = $this->client([
            [200, self::SITE],
            [200, ['parse' => ['text' => '<p>Hi</p>']]],
            [200, ['query' => ['pages' => [['title' => 'X', 'revisions' => [['slots' => ['main' => ['content' => 'Hi']]]]]]]]],
            [200, ['query' => ['pages' => [['title' => 'Y', 'missing' => true]]]]],
        ]);

        $this->assertSame('<p>Hi</p>', $client->render('X'));
        $this->assertSame('Hi', $client->source('X'));
        $this->assertNull($client->source('Y'));
    }

    public function test_api_error_throws(): void
    {
        $client = $this->client([[200, self::SITE], [200, ['error' => ['code' => 'missingtitle', 'info' => 'No such page.']]]]);

        $this->expectException(WikiException::class);
        $this->expectExceptionMessage('No such page.');
        $client->render('Nope');
    }

    public function test_retries_then_succeeds(): void
    {
        $client = $this->client([[200, self::SITE], [503, ''], [503, ''], [200, ['parse' => ['text' => 'ok']]]]);

        $this->assertSame('ok', $client->render('X'));
        $this->assertSame([1, 2], $this->sleeps);
    }

    public function test_gives_up_after_three_attempts(): void
    {
        $client = $this->client([[200, self::SITE], [503, ''], [503, ''], [503, '']]);

        $this->expectException(WikiException::class);
        $client->render('X');
    }

    public function test_render_without_text_throws(): void
    {
        $this->expectException(WikiException::class);
        $this->client([[200, self::SITE], [200, ['parse' => ['title' => 'X']]]])->render('X');
    }
}
