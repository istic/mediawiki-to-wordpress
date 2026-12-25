<?php

namespace Ludoistic\WikiImport;

/**
 * Sends visitors using an old wiki address to its new home.
 */
class OldAddressRedirector
{
    public function __construct(private AddressMap $addressMap) {}

    public function redirect(): void
    {
        $target = $this->target(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
        if ($target !== null && wp_redirect($target, 301)) {
            exit;
        }
    }

    public function target(string $requestUri): ?string
    {
        [$path, $query] = explode('?', $requestUri, 2) + [1 => ''];
        $path = $this->normalise($path);
        $key = $this->key($path, $query);
        $entry = $key === null ? null : $this->addressMap->lookup($key);
        $post = $entry === null ? null : get_post($entry['id']);
        if ($post === null || ! in_array($post->post_status, ['publish', 'inherit'], true)) {
            return null;
        }
        if (! is_404() && ! $this->addressMap->hasExactly($key)) {
            // WordPress has something at this address, and it only resembles an old one.
            return null;
        }

        $url = $post->post_type === 'attachment' ? (string) wp_get_attachment_url($post->ID) : (string) get_permalink($post);
        if ($path === $this->pathOf($url)) {
            return null;
        }

        return $url.($entry['fragment'] === '' ? '' : '#'.rawurlencode($entry['fragment']));
    }

    /** The address map key a request refers to. */
    private function key(string $path, string $query): ?string
    {
        if (preg_match('~^w/index\.php(?:/(.+))?$~', $path, $match)) {
            parse_str($query, $arguments);
            $path = $match[1] ?? $arguments['title'] ?? '';
        } elseif (preg_match('~^w/images/thumb/\w/\w\w/([^/]+)/[^/]+$~', $path, $match) || preg_match('~^w/images/(?:.+/)?([^/]+)$~', $path, $match)) {
            $path = 'File:'.$match[1];
        }
        if (! is_string($path) || $path === '') {
            return null;
        }

        return str_replace(' ', '_', preg_replace('/^(?:File|Image|Media):\s*/i', 'File:', $path));
    }

    private function pathOf(string $url): string
    {
        return $this->normalise((string) wp_parse_url($url, PHP_URL_PATH));
    }

    private function normalise(string $path): string
    {
        return trim(rawurldecode($path), '/');
    }
}
