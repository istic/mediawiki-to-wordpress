<?php

/**
 * Requests every old wiki address on an imported subsite, and lists those that don't reach a page or file.
 *
 * Usage: php bin/check-addresses.php https://old-wiki.example.com https://game.example.com
 */
if ($argc !== 3) {
    fwrite(STDERR, "Usage: php bin/check-addresses.php <wiki-url> <subsite-url>\n");
    exit(2);
}
[, $wiki, $site] = array_map(static fn (string $argument): string => rtrim($argument, '/'), $argv);

/** @return array<string, mixed> */
$fetch = static function (string $url): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'mediawiki-to-wordpress/1.0']);
    $body = json_decode((string) curl_exec($curl), true);
    if (! isset($body['query'])) {
        fwrite(STDERR, "No usable answer from $url\n");
        exit(2);
    }

    return $body;
};

$addresses = [];
foreach (['allpages' => ['apnamespace' => 0, 'aplimit' => 500], 'allimages' => ['ailimit' => 500]] as $list => $query) {
    $continue = [];
    do {
        $response = $fetch("$wiki/w/api.php?".http_build_query(['action' => 'query', 'format' => 'json', 'formatversion' => 2, 'list' => $list] + $query + $continue));
        foreach ($response['query'][$list] as $item) {
            $title = str_replace(' ', '_', ($list === 'allimages' ? 'File:' : '').($item['name'] ?? $item['title']));
            $addresses[] = '/'.str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode($title));
        }
        $continue = $response['continue'] ?? [];
    } while ($continue !== []);
}

$failed = 0;
foreach (array_chunk($addresses, 6) as $batch) {
    $multi = curl_multi_init();
    $handles = [];
    foreach ($batch as $address) {
        $curl = curl_init($site.$address);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 30, CURLOPT_RANGE => '0-0']);
        curl_multi_add_handle($multi, $curl);
        $handles[$address] = $curl;
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi);
    } while ($running > 0);
    foreach ($handles as $address => $curl) {
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (! in_array($status, [200, 206], true)) {
            $failed++;
            echo $status, ' ', rawurldecode($address), "\n";
        }
    }
}

echo count($addresses), " addresses checked, $failed did not work.\n";
exit($failed === 0 ? 0 : 1);
