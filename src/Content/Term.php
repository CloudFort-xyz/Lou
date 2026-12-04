<?php

declare(strict_types=1);

namespace Lou\Content;

/** One term of a taxonomy in one language (an entry of site/content/terms/<taxonomy>/<lang>.json). */
final class Term
{
    /** @param array<string, mixed> $fields */
    public function __construct(
        public readonly string $taxonomy,
        public readonly string $id,
        public readonly string $lang,
        public readonly string $slug,
        public readonly string $name,
        public readonly string $description,
        public readonly ?string $parent,
        public readonly array $fields,
    ) {
    }

    /** The page id of this term's archive page. */
    public function pageId(): string
    {
        return $this->taxonomy . ':' . $this->id;
    }
}
