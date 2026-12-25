<?php

namespace Ludoistic\WikiImport;

/**
 * Follows wiki redirects to the page they end at.
 */
class RedirectResolver
{
    /** @var array<string, true> */
    private array $pages;

    /** @var array<string, string> Lower-case title => real title. Pages win over redirects. */
    private array $byLowerCase = [];

    /**
     * @param  array<string, array{to: string, fragment: string}>  $redirects
     * @param  string[]  $pageTitles
     */
    public function __construct(private array $redirects, array $pageTitles)
    {
        $this->pages = array_fill_keys($pageTitles, true);
        foreach ([...$pageTitles, ...array_keys($redirects)] as $title) {
            $this->byLowerCase[mb_strtolower((string) $title)] ??= (string) $title;
        }
    }

    /** @return array{title: string, fragment: string}|null */
    public function resolve(string $title): ?array
    {
        $title = trim(str_replace('_', ' ', $title));
        $fragment = '';
        $seen = [];

        while (true) {
            if (! isset($this->pages[$title]) && ! isset($this->redirects[$title])) {
                $title = $this->byLowerCase[mb_strtolower($title)] ?? null;
            }
            if ($title === null || isset($seen[$title])) {
                return null;
            }
            if (isset($this->pages[$title])) {
                return ['title' => $title, 'fragment' => $fragment];
            }

            $seen[$title] = true;
            $redirect = $this->redirects[$title];
            $title = $redirect['to'];
            if ($redirect['fragment'] !== '') {
                $fragment = str_replace(' ', '_', $redirect['fragment']);
            }
        }
    }
}
