<?php

namespace Ludoistic\WikiImport;

/**
 * Saves wiki pages as WordPress pages, without overwriting edits made in WordPress.
 */
class PageImporter
{
    public const WIKI_ID = '_wiki_page_id';

    /**
     * The page as last imported, and the site's address at the time. Kept in
     * full because a site can move to a domain its pages already mention, and
     * a hash can't tell a rewritten link from text that was always there.
     */
    private const SAVED = '_wiki_saved';

    /** What is about to be saved, so that an interrupted save isn't taken for an edit. */
    private const PENDING = '_wiki_pending';

    public function __construct(private int $authorId) {}

    public function find(int $wikiId): ?int
    {
        $ids = get_posts([
            'post_type' => 'page',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'],
            'meta_key' => self::WIKI_ID,
            'meta_value' => (string) $wikiId,
            'fields' => 'ids',
            'numberposts' => 1,
        ]);

        return $ids[0] ?? null;
    }

    /** @return array<int, int> Wiki page ID => page ID, for every imported page. */
    public function all(): array
    {
        $ids = get_posts([
            'post_type' => 'page',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
            'meta_key' => self::WIKI_ID,
            'fields' => 'ids',
            'numberposts' => -1,
        ]);
        $pages = [];
        foreach ($ids as $id) {
            $pages[(int) get_post_meta($id, self::WIKI_ID, true)] = $id;
        }

        return $pages;
    }

    /** Finds the page, or creates an empty draft holding its address. */
    public function ensureShell(int $wikiId, string $title): int
    {
        $id = $this->find($wikiId);
        if ($id !== null) {
            return $id;
        }

        $id = wp_insert_post(wp_slash([
            'post_type' => 'page',
            'post_status' => 'draft',
            'post_title' => $title,
            'post_name' => wp_unique_post_slug(sanitize_title($title), 0, 'publish', 'page', 0),
            'post_author' => $this->authorId,
            'meta_input' => [self::WIKI_ID => $wikiId, self::SAVED => $this->snapshot($title, '')],
        ]), true);
        if (is_wp_error($id)) {
            throw new WikiException("Could not create \"$title\": ".$id->get_error_message());
        }

        return $id;
    }

    /** @return string One of created, updated, unchanged, kept (edited in WordPress), conflict (edited in both). */
    public function save(int $postId, string $title, string $content, bool $overwrite = false): string
    {
        // The wiki may allow markup that WordPress doesn't trust subsite editors with.
        $content = wp_kses($content, 'post');
        $post = get_post($postId);
        $saved = get_post_meta($postId, self::SAVED, true) ?: [];
        $pending = get_post_meta($postId, self::PENDING, true) ?: [];
        $isNew = empty($saved['imported']);
        $sourceChanged = $isNew || ! $this->matches($saved, $title, $content, 'source_');
        $edited = $post->post_status === 'trash'
            || (! $this->matches($saved, $post->post_title, $post->post_content) && ! $this->matches($pending, $post->post_title, $post->post_content));

        if (! $overwrite) {
            if ($edited) {
                return $sourceChanged && ! $this->onlyAddressesDiffer($saved, $title, $content) ? 'conflict' : 'kept';
            }
            if (! $sourceChanged) {
                return 'unchanged';
            }
        }

        update_post_meta($postId, self::PENDING, wp_slash($this->snapshot($title, $content)));
        $update = ['ID' => $postId, 'post_title' => $title, 'post_content' => $content];
        if ($isNew || $post->post_status === 'trash') {
            $update['post_status'] = 'publish';
        }

        $result = WithoutFilters::run(static fn () => wp_update_post(wp_slash($update), true));
        if (is_wp_error($result)) {
            throw new WikiException("Could not save \"$title\": ".$result->get_error_message());
        }

        $post = get_post($postId);
        $snapshot = ['imported' => '1'] + $this->snapshot($post->post_title, $post->post_content);
        if ($post->post_title !== $title || $post->post_content !== $content) {
            $snapshot += ['source_title' => $title, 'source_content' => $content];
        }
        update_post_meta($postId, self::SAVED, wp_slash($snapshot));
        delete_post_meta($postId, self::PENDING);

        return $isNew ? 'created' : 'updated';
    }

    /** @return array<string, string> */
    private function snapshot(string $title, string $content): array
    {
        return ['home' => home_url(), 'title' => $title, 'content' => $content];
    }

    /**
     * Whether a page is the same as a snapshot, allowing for the site having moved since.
     *
     * @param  array<string, string>  $snapshot
     * @param  string  $prefix  "source_" to compare with what the importer produced, where WordPress stored something else.
     */
    private function matches(array $snapshot, string $title, string $content, string $prefix = ''): bool
    {
        if ($snapshot === []) {
            return false;
        }
        $moved = static fn (string $text): string => str_replace($snapshot['home'], home_url(), $text);

        return $title === $moved($snapshot[$prefix.'title'] ?? $snapshot['title'])
            && $content === $moved($snapshot[$prefix.'content'] ?? $snapshot['content']);
    }

    /**
     * Whether the wiki's side of a page is the same apart from where other pages have been filed.
     * Only addresses ending in a slash are pages, so a replaced image still counts as a change.
     *
     * @param  array<string, string>  $saved
     */
    private function onlyAddressesDiffer(array $saved, string $title, string $content): bool
    {
        $flatten = static fn (string $text): string => (string) preg_replace('~'.preg_quote(home_url('/'), '~').'(?:[^/"#?\s<]+/)+(?=[^/"#?\s<]+/["#?\s<])~', home_url('/'), $text);
        $snapshot = ['home' => $saved['home'] ?? '', 'title' => $saved['source_title'] ?? $saved['title'] ?? '', 'content' => $saved['source_content'] ?? $saved['content'] ?? ''];

        return ! empty($saved['imported'])
            && $title === $snapshot['title']
            && $flatten($content) === $flatten(str_replace($snapshot['home'], home_url(), $snapshot['content']));
    }
}
