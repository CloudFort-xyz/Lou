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
 *
 * Optional: "feed": true (or a number of entries, 1–100) builds an Atom feed of the newest entries per language
 * at <base page>/feed.xml; "schema": "Article" (or NewsArticle, BlogPosting) adds Article structured data to
 * every entry page. Both need a base page.
 */
final class Collection
{
    private const KEYS = ['label', 'singular', 'base', 'template', 'sort', 'taxonomies', 'fields', 'search', 'description', 'feed', 'schema'];
    /** schema.org types a collection's entry pages can describe themselves as (JSON-LD). */
    public const SCHEMA_TYPES = ['Article', 'NewsArticle', 'BlogPosting'];
    public const FEED_DEFAULT = 20;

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
        public readonly int $feed = 0,
        public readonly ?string $schema = null,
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
        $feed = $d['feed'] ?? false;
        $feed = match (true) {
            $feed === true => self::FEED_DEFAULT,
            $feed === false, $feed === null => 0,
            is_int($feed) && $feed >= 1 && $feed <= 100 => $feed,
            default => throw new LouException("$file: \"feed\" is true, false or a number of entries from 1 to 100"),
        };
        $schema = $d['schema'] ?? null;
        if ($schema !== null && !in_array($schema, self::SCHEMA_TYPES, true)) {
            throw new LouException("$file: \"schema\" is one of " . implode(', ', self::SCHEMA_TYPES));
        }
        if (($feed > 0 || $schema !== null) && $base === null) {
            throw new LouException("$file: \"feed\" and \"schema\" need a \"base\" page, because entries without pages have no addresses");
        }
        return new self($id, self::labels($d['label'] ?? $id, $file), self::labels($d['singular'] ?? ($d['label'] ?? $id), $file),
            $base, $template, $sort, array_map('strval', $tax), Fields::parse($d['fields'] ?? null, $file),
            ($d['search'] ?? true) !== false, (string) ($d['description'] ?? ''), $feed, $schema);
    }

    /**
     * The field that holds an entry's publication date: the sort field when it is a date, else the first
     * date or datetime field. Null when the collection has no date field.
     */
    public function dateField(): ?string
    {
        $sort = ltrim($this->sort, '-');
        $isDate = fn (string $n): bool => in_array($this->fields->defs[$n]['type'] ?? '', ['date', 'datetime'], true);
        if ($isDate($sort)) {
            return $sort;
        }
        foreach (array_keys($this->fields->defs) as $name) {
            if ($isDate((string) $name)) {
                return (string) $name;
            }
        }
        return null;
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
