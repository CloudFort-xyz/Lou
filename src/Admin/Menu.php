<?php

declare(strict_types=1);

namespace Lou\Admin;

/**
 * The admin's side menu, WordPress style: top-level sections, some with sub-pages.
 *
 * The menu itself is declared in views/_menu.php as a plain list. Each entry is '-' (a separator) or an array:
 *
 *   'route'    => 'backups'            the screen it opens; may carry query values: 'backups&step=create'
 *   'label'    => $t->plain('Backups')
 *   'icon'     => 'archive'            top level only, a key of the layout's icon set
 *   'role'     => 'admin'              the lowest role that sees it (default contributor)
 *   'match'    => ['backup', 'download'] other routes that belong to it (it always matches its own route)
 *   'count'    => 3                    an optional badge
 *   'title'    => '3 staged'           the badge's tooltip
 *   'children' => [ [...], ... ]       sub-pages, same keys without icon and children
 *
 * A section with sub-pages links to its first visible sub-page and opens (shows its sub-pages) while one of them is
 * the current screen. A section left with a single visible sub-page for this role is shown as a plain item.
 */
final class Menu
{
    /**
     * The entries this role can see, with separators tidied up and the current page marked.
     *
     * @param list<array<string, mixed>|string> $items as declared in views/_menu.php
     * @param array<string, mixed> $query the request's query values (r is the route)
     * @return list<array<string, mixed>|string> each array gets 'href' (a query string, e.g. "r=backups"),
     *         'current' (this link is the open screen), 'open' (a sub-page of it is), and 'children'
     */
    public static function build(array $items, string $role, array $query): array
    {
        $out = [];
        foreach ($items as $item) {
            if ($item === '-') {
                $out[] = '-';
                continue;
            }
            if (!Users::atLeast($role, (string) ($item['role'] ?? 'contributor'))) {
                continue;
            }
            $children = array_values(array_filter($item['children'] ?? [],
                static fn (array $c): bool => Users::atLeast($role, (string) ($c['role'] ?? 'contributor'))));
            if ($children === [] && isset($item['children'])) {
                continue;
            }
            if (count($children) === 1) {
                // nothing to choose from: one plain item that opens the only sub-page
                $only = $children[0];
                $item['route'] = $only['route'];
                $item['match'] = [...($item['match'] ?? []), ...($only['match'] ?? [])];
                $children = [];
            }
            if ($children === []) {
                $item['current'] = self::score($item, $query) > 0;
                $item['open'] = false;
            } else {
                // the most specific sub-page wins, so 'backups&step=create' beats plain 'backups'
                $scores = array_map(static fn (array $c): int => self::score($c, $query), $children);
                $best = max($scores);
                $hit = $best > 0 ? array_search($best, $scores, true) : false;
                foreach ($children as $k => $c) {
                    $children[$k]['current'] = $k === $hit;
                    $children[$k]['href'] = self::href((string) $c['route']);
                    $children[$k]['count'] = (int) ($c['count'] ?? 0);
                }
                $item['route'] = $children[0]['route'];
                $item['current'] = false;
                $item['open'] = $hit !== false || self::score(['route' => '', 'match' => $item['match'] ?? []], $query) > 0;
            }
            $item['children'] = $children;
            $item['href'] = self::href((string) $item['route']);
            $item['count'] = (int) ($item['count'] ?? 0);
            $out[] = $item;
        }
        // no separator first, last or twice in a row
        $tidy = [];
        foreach ($out as $item) {
            if ($item === '-' && ($tidy === [] || end($tidy) === '-')) {
                continue;
            }
            $tidy[] = $item;
        }
        if ($tidy !== [] && end($tidy) === '-') {
            array_pop($tidy);
        }
        return $tidy;
    }

    /** "backups&step=create" → "r=backups&step=create" (values URL-encoded). */
    private static function href(string $route): string
    {
        [$r, $params] = self::parse($route);
        return http_build_query(['r' => $r] + $params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * How well an entry matches the request: 0 = not at all, otherwise 1 + the number of query values it named.
     *
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $query
     */
    private static function score(array $entry, array $query): int
    {
        $route = (string) ($query['r'] ?? 'dashboard');
        $best = 0;
        foreach ([(string) $entry['route'], ...($entry['match'] ?? [])] as $spec) {
            if ($spec === '') {
                continue;
            }
            [$r, $params] = self::parse((string) $spec);
            if ($r !== $route) {
                continue;
            }
            foreach ($params as $k => $v) {
                if ((string) ($query[$k] ?? '') !== (string) $v) {
                    continue 2;
                }
            }
            $best = max($best, 1 + count($params));
        }
        return $best;
    }

    /** @return array{0: string, 1: array<string, string>} */
    private static function parse(string $spec): array
    {
        $parts = explode('&', $spec, 2);
        $params = [];
        if (isset($parts[1])) {
            parse_str($parts[1], $params);
        }
        return [$parts[0], array_map('strval', array_filter($params, 'is_scalar'))];
    }
}
