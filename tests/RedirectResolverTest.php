<?php

namespace Ludoistic\WikiImport\Tests;

use Ludoistic\WikiImport\RedirectResolver;
use WP_UnitTestCase;

class RedirectResolverTest extends WP_UnitTestCase
{
    /** @param array<string, array{0: string, 1?: string}> $redirects */
    private function resolver(array $redirects, array $pages): RedirectResolver
    {
        return new RedirectResolver(array_map(
            static fn (array $redirect): array => ['to' => $redirect[0], 'fragment' => $redirect[1] ?? ''],
            $redirects
        ), $pages);
    }

    public function test_page_resolves_to_itself(): void
    {
        $this->assertSame(['title' => 'A', 'fragment' => ''], $this->resolver([], ['A'])->resolve('A'));
    }

    public function test_follows_a_chain(): void
    {
        $resolver = $this->resolver(['A' => ['B'], 'B' => ['C']], ['C']);

        $this->assertSame('C', $resolver->resolve('A')['title']);
    }

    public function test_last_fragment_in_a_chain_wins(): void
    {
        $resolver = $this->resolver(['A' => ['B', 'First part'], 'B' => ['C', 'Second part'], 'D' => ['E', 'Kept part'], 'E' => ['C']], ['C']);

        $this->assertSame('Second_part', $resolver->resolve('A')['fragment']);
        $this->assertSame('Kept_part', $resolver->resolve('D')['fragment']);
    }

    public function test_loops_and_missing_targets_are_null(): void
    {
        $resolver = $this->resolver(['A' => ['B'], 'B' => ['A'], 'C' => ['Nowhere']], ['Z']);

        $this->assertNull($resolver->resolve('A'));
        $this->assertNull($resolver->resolve('C'));
        $this->assertNull($resolver->resolve('Unknown'));
    }

    public function test_exact_title_beats_different_capitals(): void
    {
        $resolver = $this->resolver(['House Di Firro' => ['Other']], ['House di Firro', 'Other']);

        $this->assertSame('House di Firro', $resolver->resolve('House di Firro')['title']);
        $this->assertSame('Other', $resolver->resolve('House Di Firro')['title']);
        $this->assertSame('House di Firro', $resolver->resolve('house di firro')['title']);
    }

    public function test_underscores_equal_spaces(): void
    {
        $this->assertSame('Combat and Injury', $this->resolver([], ['Combat and Injury'])->resolve('Combat_and_Injury')['title']);
    }
}
