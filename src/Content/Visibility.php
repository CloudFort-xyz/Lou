<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\LouException;

/**
 * Whether a page or a collection entry is on the site (SPEC 4, "Visibility"):
 *
 * - live (no "visibility" key): built, listed, in the menu, the sitemap and the search;
 * - unlisted: built and reachable by its address, but left out of the menu, lists, the sitemap, the search and
 *   feeds, and marked noindex;
 * - hidden: not built on the live site at all; its address sends visitors to the parent page with a temporary
 *   redirect, so showing it again needs no clean-up. Previews and the editor still build it (like unlisted).
 *
 * A page's children follow it, and a collection's entries follow their base page: the effective visibility is
 * the strictest one on the way up.
 */
final class Visibility
{
    public const LIVE = 'live';
    public const UNLISTED = 'unlisted';
    public const HIDDEN = 'hidden';
    public const ALL = [self::LIVE, self::UNLISTED, self::HIDDEN];

    private const RANK = [self::LIVE => 0, self::UNLISTED => 1, self::HIDDEN => 2];

    /**
     * The visibility a page or entry file sets ("visibility"; missing = live).
     * @param array<string, mixed> $data
     */
    public static function of(array $data, string $where = ''): string
    {
        $v = $data['visibility'] ?? self::LIVE;
        if (!is_string($v) || !in_array($v, self::ALL, true)) {
            throw new LouException(($where !== '' ? "$where: " : '') . '"visibility" must be "live", "unlisted" or "hidden"');
        }
        return $v;
    }

    /** The stricter of two visibilities (hidden > unlisted > live). */
    public static function stricter(string $a, string $b): string
    {
        return self::RANK[$a] >= self::RANK[$b] ? $a : $b;
    }

    /** Normalises what a form or an assistant sends ("show", "on" …) to one of ALL, or null when it isn't one. */
    public static function parse(mixed $v): ?string
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';
        return match ($v) {
            'live', 'show', 'visible', 'published', 'public' => self::LIVE,
            'unlisted', 'link', 'link-only'                  => self::UNLISTED,
            'hidden', 'hide', 'off'                          => self::HIDDEN,
            default                                          => null,
        };
    }
}
