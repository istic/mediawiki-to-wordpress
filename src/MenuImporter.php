<?php

namespace Ludoistic\WikiImport;

/**
 * Builds a menu from the wiki's sidebar. It only ever does so once, so later edits are safe.
 */
class MenuImporter
{
    public const NAME = 'Wiki menu';

    /** Marks a menu that is still being built, so that an interrupted one is rebuilt. */
    private const UNFINISHED = '_wiki_menu_unfinished';

    /**
     * @param  callable(string): ?int  $pageId
     * @return string[] Entries with no page to link to.
     */
    public function import(string $wikitext, callable $pageId): array
    {
        $existing = wp_get_nav_menu_object(self::NAME);
        if ($existing && ! get_term_meta($existing->term_id, self::UNFINISHED, true)) {
            return [];
        }
        if ($existing) {
            wp_delete_nav_menu($existing->term_id);
        }

        $menuId = wp_create_nav_menu(self::NAME);
        if (is_wp_error($menuId)) {
            throw new WikiException('Could not create the menu: '.$menuId->get_error_message());
        }
        add_term_meta($menuId, self::UNFINISHED, '1');
        $unresolved = [];

        foreach ($this->parse($wikitext) as $group) {
            $children = [];
            foreach ($group['entries'] as $entry) {
                $item = $this->item($entry, $pageId);
                if ($item === null) {
                    $unresolved[] = $entry;
                } else {
                    $children[] = $item;
                }
            }

            if ($group['entries'] === []) {
                $item = $this->item($group['label'], $pageId);
                if ($item === null) {
                    $unresolved[] = $group['label'];
                } else {
                    $this->add($menuId, $item);
                }
            } elseif ($children !== []) {
                $parent = $this->add($menuId, ['menu-item-type' => 'custom', 'menu-item-title' => $group['label'], 'menu-item-url' => '#']);
                foreach ($children as $child) {
                    $this->add($menuId, $child + ['menu-item-parent-id' => $parent]);
                }
            }
        }

        if (isset(get_registered_nav_menus()['primary'])) {
            set_theme_mod('nav_menu_locations', ['primary' => $menuId] + get_nav_menu_locations());
        }

        delete_term_meta($menuId, self::UNFINISHED);

        return $unresolved;
    }

    /** @return list<array{label: string, entries: string[]}> */
    private function parse(string $wikitext): array
    {
        $groups = [];
        foreach (preg_split('/\R/', $wikitext) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($line[0] === '*' && $groups !== []) {
                $groups[array_key_last($groups)]['entries'][] = trim(ltrim($line, '*'));
            } else {
                $groups[] = ['label' => rtrim(ltrim($line, '* '), ', '), 'entries' => []];
            }
        }

        return $groups;
    }

    /**
     * @param  callable(string): ?int  $pageId
     * @return array<string, mixed>|null
     */
    private function item(string $entry, callable $pageId): ?array
    {
        if (preg_match('~^\[(https?://\S+)\s+(.+)\]$~', $entry, $match)) {
            return ['menu-item-type' => 'custom', 'menu-item-title' => $match[2], 'menu-item-url' => $match[1]];
        }

        [$title, $label] = array_map('trim', explode('|', trim($entry, '[]'), 2)) + [1 => ''];
        $id = $pageId($title);

        return $id === null ? null : [
            'menu-item-type' => 'post_type',
            'menu-item-object' => 'page',
            'menu-item-object-id' => $id,
            'menu-item-title' => $label !== '' ? $label : $title,
        ];
    }

    /** @param  array<string, mixed>  $item */
    private function add(int $menuId, array $item): int
    {
        $id = wp_update_nav_menu_item($menuId, 0, wp_slash($item) + ['menu-item-status' => 'publish']);
        if (is_wp_error($id)) {
            throw new WikiException('Could not add to the menu: '.$id->get_error_message());
        }

        return $id;
    }
}
