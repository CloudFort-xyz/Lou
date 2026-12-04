<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\LouException;

/**
 * A taxonomy (categories, tags): site/taxonomies/<id>.json. Its terms are in site/content/terms/<id>/<lang>.json.
 *
 *   { "label": {"en": "Topics", "hu": "Témák"}, "base": "news", "path": {"en": "topic", "hu": "tema"},
 *     "nested": false, "per_page": 10, "fields": { … } }
 *
 * With a "base" page id, each term that has entries gets a page at /<base>/<path>/<term slug>/ (and paged
 * /…/page/2/), rendered with templates/term-<id>.php or templates/term.php. Set "archive": false to skip them.
 */
final class Taxonomy
{
    private const KEYS = ['label', 'singular', 'base', 'path', 'nested', 'archive', 'template', 'per_page', 'fields', 'editors_add_terms', 'description'];

    /**
     * @param array<string, string>|string $label
     * @param array<string, string>|string $singular
     * @param array<string, string>|string $path
     */
    public function __construct(
        public readonly string $id,
        public readonly array|string $label,
        public readonly array|string $singular,
        public readonly ?string $base,
        public readonly array|string $path,
        public readonly bool $nested,
        public readonly bool $archive,
        public readonly ?string $template,
        public readonly int $perPage,
        public readonly Fields $fields,
        public readonly bool $editorsAddTerms,
        public readonly string $description,
    ) {
    }

    public static function fromArray(string $id, array $d, string $file): self
    {
        if ($unknown = array_diff(array_keys($d), self::KEYS)) {
            throw new LouException("$file: unknown key " . implode(', ', $unknown) . ' (known: ' . implode(', ', self::KEYS) . ')');
        }
        $base = isset($d['base']) && $d['base'] !== '' ? (string) $d['base'] : null;
        $path = Collection::labels($d['path'] ?? $id, $file);
        foreach ((array) $path as $p) {
            if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $p)) {
                throw new LouException("$file: \"path\" '$p' must be lowercase ASCII letters, digits and dashes");
            }
        }
        $template = isset($d['template']) ? (string) $d['template'] : null;
        if ($template !== null && !preg_match('/^[a-z0-9_\-]+$/', $template)) {
            throw new LouException("$file: invalid template name '$template'");
        }
        $perPage = $d['per_page'] ?? 10;
        if (!is_int($perPage) || $perPage < 0 || $perPage > 500) {
            throw new LouException("$file: \"per_page\" must be a whole number from 0 (all on one page) to 500");
        }
        return new self($id, Collection::labels($d['label'] ?? $id, $file), Collection::labels($d['singular'] ?? ($d['label'] ?? $id), $file),
            $base, $path, ($d['nested'] ?? false) === true, $base !== null && ($d['archive'] ?? true) !== false, $template, $perPage,
            Fields::parse($d['fields'] ?? null, $file), ($d['editors_add_terms'] ?? true) !== false, (string) ($d['description'] ?? ''));
    }
}
