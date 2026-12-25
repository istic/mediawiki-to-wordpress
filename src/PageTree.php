<?php

namespace Ludoistic\WikiImport;

use SplPriorityQueue;

/**
 * Works out which hub page each wiki page belongs under, from the links between them.
 *
 * Follows the shortest path from the menu. Being listed by a hub counts for
 * much more than being mentioned in a sentence, so a world belongs to the list
 * of worlds rather than to whichever page happens to mention it first.
 */
class PageTree
{
    private const LISTED = 1;

    private const MENTIONED = 3;

    /** Far enough away that the main page only claims what no hub leads to. */
    private const MAIN_PAGE_DISTANCE = 1000;

    /** @var array<string, array<string, bool>> Page => page it links to => whether it lists it */
    private array $links;

    /** @var array<string, int> */
    private array $distances;

    /**
     * @param  string[]  $menu  Pages in the menu. They stay at the top level and aren't returned.
     * @param  array<string, list<array{title: string, leads: bool}>>  $links  Page => links in the order they appear.
     * @return array<string, array{parent: ?string, order: int, alternatives: string[]}> Pages nothing leads to are left out.
     */
    public function build(array $menu, array $links, string $mainPage): array
    {
        $this->links = array_map([$this, 'distinct'], $links);
        $this->measure($menu, $mainPage);

        $tree = [];
        foreach (array_keys($this->distances) as $title) {
            $title = (string) $title;
            if ($title !== $mainPage && ! in_array($title, $menu, true)) {
                $tree[$title] = $this->place($title, $mainPage);
            }
        }

        return $tree;
    }

    /**
     * @param  list<array{title: string, leads: bool}>  $links
     * @return array<string, bool> A page both mentioned and listed counts from where it's listed.
     */
    private function distinct(array $links): array
    {
        $distinct = [];
        foreach ($links as $link) {
            if ($link['leads'] && ($distinct[$link['title']] ?? null) === false) {
                unset($distinct[$link['title']]);
            }
            $distinct[$link['title']] ??= $link['leads'];
        }

        return $distinct;
    }

    /** @param  string[]  $menu */
    private function measure(array $menu, string $mainPage): void
    {
        $this->distances = array_fill_keys($menu, 0) + [$mainPage => self::MAIN_PAGE_DISTANCE];
        $queue = new SplPriorityQueue;
        foreach ($this->distances as $title => $distance) {
            $queue->insert([(string) $title, $distance], -$distance);
        }

        while (! $queue->isEmpty()) {
            [$from, $distance] = $queue->extract();
            if ($distance > $this->distances[$from]) {
                continue;
            }
            foreach ($this->links[$from] ?? [] as $to => $listed) {
                $next = $distance + $this->length($listed);
                if ($to !== $mainPage && $next < ($this->distances[$to] ?? PHP_INT_MAX)) {
                    $this->distances[$to] = $next;
                    $queue->insert([(string) $to, $next], -$next);
                }
            }
        }
    }

    /** @return array{parent: ?string, order: int, alternatives: string[]} */
    private function place(string $title, string $mainPage): array
    {
        $hubs = [];
        foreach ($this->links as $hub => $links) {
            if (isset($links[$title], $this->distances[$hub]) && $this->distances[$title] === $this->distances[$hub] + $this->length($links[$title])) {
                $hubs[(string) $hub] = count(array_filter($links));
            }
        }
        arsort($hubs);
        $names = array_map('strval', array_keys($hubs));
        $parent = $names[0];
        $order = 1 + (int) array_search($title, array_map('strval', array_keys($this->links[$parent])), true);
        if ($parent === $mainPage) {
            return ['parent' => null, 'order' => $order, 'alternatives' => []];
        }

        return [
            'parent' => $parent,
            'order' => $order,
            'alternatives' => $this->links[$parent][$title] ? array_slice($names, 1) : [...array_slice($names, 1), 'only mentioned in passing'],
        ];
    }

    private function length(bool $listed): int
    {
        return $listed ? self::LISTED : self::MENTIONED;
    }
}
