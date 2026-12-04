<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\LouException;

/**
 * A collection (a WordPress post type): site/collections/<id>.json.
 *
 *   { "label": {"en": "News"}, "singular": {"en": "News item"}, "base": "news", "template": "news-item",
 *     "sort": "-date", "taxonomies": ["topic"], "fields": { … } }
 *
 * With a "base" page id, every entry is built as a page under that page's URL (/news/<slug>/) with the
 * collection's template; without one, entries have no pages of their own and are only listed by templates
 * (team members, testimonials, logos).
 */
final class Collection
{
    private const KEYS = ['label', 'singular', 'base', 'template', 'sort', 'taxonomies', 'fields', 'search', 'description'];

    /**
     * @param array<string, string>|string $label
     * @param array<string, string>|string $singular
     * @param list<string> $taxonomies
     */
    public function __construct(
        public readonly string $id,
        public readonly array|string $label,
        public readonly array|string $singular,
        public readonly ?string $base,
        public readonly string $template,
        public readonly string $sort,
        public readonly array $taxonomies,
        public readonly Fields $fields,
        public readonly bool $search,
        public readonly string $description,
    ) {
    }

    public static function fromArray(string $id, array $d, string $file): self
    {
        if ($unknown = array_diff(array_keys($d), self::KEYS)) {
            throw new LouException("$file: unknown key " . implode(', ', $unknown) . ' (known: ' . implode(', ', self::KEYS) . ')');
        }
        $base = isset($d['base']) && $d['base'] !== '' ? (string) $d['base'] : null;
        $template = (string) ($d['template'] ?? $id);
        if (!preg_match('/^[a-z0-9_\-]+$/', $template)) {
            throw new LouException("$file: invalid template name '$template'");
        }
        $sort = (string) ($d['sort'] ?? 'title');
        if (!preg_match('/^-?[a-z][a-z0-9_]*$/', $sort)) {
            throw new LouException("$file: \"sort\" is a field name, or title, date or order, with - in front for newest/highest first");
        }
        $tax = $d['taxonomies'] ?? [];
        if (!is_array($tax) || !array_is_list($tax)) {
            throw new LouException("$file: \"taxonomies\" must be a list of taxonomy ids");
        }
        return new self($id, self::labels($d['label'] ?? $id, $file), self::labels($d['singular'] ?? ($d['label'] ?? $id), $file),
            $base, $template, $sort, array_map('strval', $tax), Fields::parse($d['fields'] ?? null, $file),
            ($d['search'] ?? true) !== false, (string) ($d['description'] ?? ''));
    }

    /** @return array<string, string>|string */
    public static function labels(mixed $v, string $file): array|string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_array($v) && !array_is_list($v)) {
            return array_map('strval', $v);
        }
        throw new LouException("$file: labels are a text or an object of language => text");
    }

    /** A label in a language: $l[$lang], else English, else the first one. */
    public static function in(array|string $l, string $lang): string
    {
        return is_string($l) ? $l : (string) ($l[$lang] ?? $l['en'] ?? (reset($l) ?: ''));
    }
}
