<?php

declare(strict_types=1);

namespace Lou\Content;

/**
 * One page in one language (site/content/pages/<id>/<lang>.json), or a page Lou makes from a collection entry,
 * a term or a further page of a paged list (see kind and pageNo).
 */
final class Page
{
    /** Reserved ids. */
    public const HOME = 'home';
    public const NOT_FOUND = 'not-found';
    /** The error pages (403, 500, 503) rendered with templates/error.php. Page ids can't start with _, so it never clashes. */
    public const ERROR = '_error';
    /** The page visitors see in maintenance mode (Build\Maintenance). Page ids can't start with _, so it never clashes. */
    public const MAINTENANCE = '_maintenance';

    /** What a page is: an ordinary page, a collection entry ("<collection>/<id>") or a term's archive ("<taxonomy>:<term>"). */
    public const KIND_PAGE = 'page';
    public const KIND_ENTRY = 'entry';
    public const KIND_TERM = 'term';

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $data   the full decoded JSON
     */
    public function __construct(
        public readonly string $id,
        public readonly string $lang,
        public readonly string $slug,
        public readonly string $title,
        public readonly string $menuLabel,
        public readonly string $description,
        public readonly string $template,
        public readonly ?string $parent,
        public readonly array $fields,
        public readonly array $data,
        public readonly string $kind = self::KIND_PAGE,
        /** 2 and up for the extra pages of a paged list (id "<page id>~<n>", see Site::pagedPages()) */
        public readonly int $pageNo = 1,
        /** Effective visibility (Visibility::LIVE, UNLISTED or HIDDEN): its own, or a stricter parent's / base page's. */
        public readonly string $visibility = Visibility::LIVE,
    ) {
    }

    /** The same page with another effective visibility. */
    public function withVisibility(string $visibility): self
    {
        return $visibility === $this->visibility ? $this : new self($this->id, $this->lang, $this->slug, $this->title,
            $this->menuLabel, $this->description, $this->template, $this->parent, $this->fields, $this->data, $this->kind,
            $this->pageNo, $visibility);
    }

    /** Built, listed and in the menu (not unlisted or hidden). */
    public function isListed(): bool
    {
        return $this->visibility === Visibility::LIVE;
    }

    public function isHidden(): bool
    {
        return $this->visibility === Visibility::HIDDEN;
    }

    /** Pages that are built but not listed in the sitemap or used as redirect sources. */
    public function isSpecial(): bool
    {
        return $this->id === self::NOT_FOUND || $this->id === self::ERROR || $this->id === self::MAINTENANCE;
    }

    /** The id without the page number of a paged list: "news~2" → "news". */
    public function baseId(): string
    {
        return self::stripPageNo($this->id);
    }

    public static function stripPageNo(string $id): string
    {
        return preg_replace('/~\d+$/', '', $id) ?? $id;
    }
}
