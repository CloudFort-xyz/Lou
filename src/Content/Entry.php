<?php

declare(strict_types=1);

namespace Lou\Content;

/**
 * One entry of a collection in one language: site/content/entries/<collection>/<id>/<lang>.json, merged with
 * the entry's shared.json (fields that are the same in every language, its terms and its order).
 */
final class Entry
{
    /**
     * @param array<string, mixed> $fields language fields with the shared ones merged in
     * @param array<string, list<string>> $terms taxonomy => term ids
     * @param array<string, mixed> $data the language file as decoded, with fields/terms/order merged
     */
    public function __construct(
        public readonly string $collection,
        public readonly string $id,
        public readonly string $lang,
        public readonly string $slug,
        public readonly string $title,
        public readonly string $description,
        public readonly array $fields,
        public readonly array $terms,
        public readonly array $data,
    ) {
    }

    /** The page id of this entry ("<collection>/<id>"), also used as its key in entry links. */
    public function key(): string
    {
        return $this->collection . '/' . $this->id;
    }
}
