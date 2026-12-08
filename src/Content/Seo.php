<?php

declare(strict_types=1);

namespace Lou\Content;

/**
 * Search engine and social sharing data for a page: the document title, robots rule, share image and
 * structured data (JSON-LD). Used by the View at build time and by the admin's page settings.
 *
 * Settings come from 'seo' in site/config.php (see DEFAULTS). Per page, the JSON may set
 * "seo_title" (used as the whole <title>), "noindex" (true hides the page from search engines and the
 * sitemap) and "share_image" (an /assets/ path; otherwise the page's first image field is used).
 * Every value returned here is unescaped: the View escapes.
 */
final class Seo
{
    public const DEFAULTS = [
        'title_pattern'   => '{page} | {site}',
        'social_tags'     => true,     // Open Graph + Twitter card tags
        'structured_data' => true,     // Organization/WebSite on home pages, BreadcrumbList elsewhere
        'share_image'     => '',       // fallback share image, e.g. /assets/img/share.jpg
        'logo'            => '',       // logo for the Organization data, e.g. /assets/img/logo.png
        'same_as'         => [],       // the organisation's profiles elsewhere (LinkedIn, Facebook…)
    ];

    /** Formats search engines and social networks read as share images (SVG is not one of them). */
    private const SHARE_FORMATS = '/\.(jpe?g|png|webp|gif)$/i';

    public function __construct(private readonly Site $site)
    {
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        $c = $this->site->app->config['seo'] ?? [];
        return (is_array($c) ? $c : []) + self::DEFAULTS;
    }

    public function enabled(string $key): bool
    {
        return (bool) $this->config()[$key];
    }

    /** {site} in the title pattern: site_name or company from Site details, else 'name' in site/config.php. */
    public function siteName(string $lang): string
    {
        $g = $this->site->globals($lang);
        foreach (['site_name', 'company'] as $k) {
            if (is_string($g[$k] ?? null) && trim($g[$k]) !== '') {
                return trim($g[$k]);
            }
        }
        return trim((string) $this->site->app->config['name']);
    }

    /**
     * The <title>: the page's own seo_title, else the title pattern ("{page} | {site}"). A page title that
     * already names the site is used as it is, so the home page doesn't say the name twice.
     */
    public function title(Page $page): string
    {
        $own = $this->ownTitle($page);
        if ($own !== '') {
            return $own;
        }
        return self::applyPattern((string) $this->config()['title_pattern'], $page->title, $this->siteName($page->lang));
    }

    public static function applyPattern(string $pattern, string $title, string $site): string
    {
        if ($pattern === '' || $site === '' || !str_contains($pattern, '{page}') || mb_stripos($title, $site) !== false) {
            return $title;
        }
        return trim(strtr($pattern, ['{page}' => $title, '{site}' => $site]));
    }

    /** Title for share cards and breadcrumbs: the seo_title or the page title, without the site name added. */
    public function shareTitle(Page $page): string
    {
        return $this->ownTitle($page) ?: $page->title;
    }

    public function ownTitle(Page $page): string
    {
        return trim((string) ($page->data['seo_title'] ?? ''));
    }

    /** Kept away from search engines: "noindex", or not live (unlisted or hidden, see Visibility). */
    public function noindex(Page $page): bool
    {
        return !empty($page->data['noindex']) || !$page->isListed();
    }

    /** Listed in sitemap.xml: not the 404 page, not hidden from search engines, not "sitemap": false. */
    public function inSitemap(Page $page): bool
    {
        return !$page->isSpecial() && !$this->noindex($page) && ($page->data['sitemap'] ?? true) !== false;
    }

    /**
     * The share image: the page's share_image, else its first image field (JPEG, PNG, WebP or GIF), else the
     * site-wide seo.share_image. Width and height come from the image field or the file.
     *
     * @return array{src: string, alt: string, width: int, height: int, from: string}|null
     */
    public function shareImage(Page $page): ?array
    {
        $own = trim((string) ($page->data['share_image'] ?? ''));
        if ($own !== '') {
            return $this->imageInfo(['src' => $own], 'page');
        }
        $found = self::firstImage($page->fields);
        if ($found !== null) {
            return $this->imageInfo($found, 'content');
        }
        $site = trim((string) $this->config()['share_image']);
        return $site !== '' ? $this->imageInfo(['src' => $site], 'site') : null;
    }

    /** @return array{src: string, alt: string, width: int, height: int, from: string} */
    private function imageInfo(array $img, string $from): array
    {
        $src = (string) $img['src'];
        $w = (int) ($img['width'] ?? 0);
        $h = (int) ($img['height'] ?? 0);
        if (($w <= 0 || $h <= 0) && ($file = $this->assetFile($src)) !== null) {
            $size = @getimagesize($file);
            [$w, $h] = $size ? [(int) $size[0], (int) $size[1]] : [0, 0];
        }
        return ['src' => $src, 'alt' => trim((string) ($img['alt'] ?? '')), 'width' => $w, 'height' => $h, 'from' => $from];
    }

    /** The file behind an /assets/ URL, if it exists. */
    public function assetFile(string $src): ?string
    {
        $path = (string) parse_url($src, PHP_URL_PATH);
        if (!str_starts_with($path, '/assets/') || str_contains($path, '..')) {
            return null;
        }
        $file = $this->site->app->siteDir . $path;
        return is_file($file) ? $file : null;
    }

    /** First {src, alt} image under /assets/ in a page's fields, depth first, in a share image format. */
    private static function firstImage(array $fields): ?array
    {
        foreach ($fields as $v) {
            if (!is_array($v)) {
                continue;
            }
            if (isset($v['src']) && is_string($v['src'])) {
                if (str_starts_with($v['src'], '/assets/') && preg_match(self::SHARE_FORMATS, (string) parse_url($v['src'], PHP_URL_PATH))) {
                    return $v;
                }
                continue;
            }
            if (($found = self::firstImage($v)) !== null) {
                return $found;
            }
        }
        return null;
    }

    public static function shareFormat(string $src): bool
    {
        return (bool) preg_match(self::SHARE_FORMATS, (string) parse_url($src, PHP_URL_PATH));
    }

    /**
     * Image fields ({src, alt}) of a page, by path, for the alt text check.
     * @return array<string, array<string, mixed>>
     */
    public static function imageFields(array $fields, string $prefix = ''): array
    {
        $out = [];
        foreach ($fields as $k => $v) {
            if (!is_array($v)) {
                continue;
            }
            $path = $prefix === '' ? (string) $k : "$prefix.$k";
            if (isset($v['src']) && is_string($v['src'])) {
                $out[$path] = $v;
            } else {
                $out += self::imageFields($v, $path);
            }
        }
        return $out;
    }

    /**
     * Structured data for the page (needs base_url): Organization and WebSite on home pages,
     * a BreadcrumbList (home → parents → page) on every other page.
     *
     * @return array<string, mixed>|null a JSON-LD document, or null when there is nothing to say
     */
    public function jsonLd(Page $page): ?array
    {
        $base = rtrim((string) $this->site->app->config['base_url'], '/');
        if ($base === '' || $page->isSpecial() || $this->noindex($page)) {
            return null;
        }
        $lang = $page->lang;
        if ($page->id === Page::HOME) {
            $c = $this->config();
            $g = $this->site->globals($lang);
            $org = ['@type' => 'Organization', '@id' => "$base/#organization", 'name' => $this->siteName($lang), 'url' => "$base/"];
            if (is_string($c['logo']) && $c['logo'] !== '') {
                $org['logo'] = self::absolute($base, $c['logo']);
            }
            foreach (['email' => 'email', 'phone' => 'telephone', 'address' => 'address'] as $from => $to) {
                if (is_string($g[$from] ?? null) && trim($g[$from]) !== '') {
                    $org[$to] = trim($g[$from]);
                }
            }
            $sameAs = array_values(array_filter((array) $c['same_as'], fn ($u) => is_string($u) && preg_match('#^https://#', $u)));
            if ($sameAs) {
                $org['sameAs'] = $sameAs;
            }
            return ['@context' => 'https://schema.org', '@graph' => [
                $org,
                ['@type' => 'WebSite', '@id' => $base . $this->site->path(Page::HOME, $lang) . '#website', 'name' => $this->siteName($lang),
                    'url' => $base . $this->site->path(Page::HOME, $lang), 'inLanguage' => $lang, 'publisher' => ['@id' => "$base/#organization"]],
            ]];
        }

        $trail = [];
        for ($p = $page; $p !== null; $p = $p->parent !== null ? $this->site->pageMeta($p->parent, $lang) : null) {
            array_unshift($trail, $p);
            if (count($trail) > 20) {
                break;
            }
        }
        $home = $this->site->pageMeta(Page::HOME, $lang);
        if ($home !== null) {
            array_unshift($trail, $home);
        }
        if (count($trail) < 2) {
            return null;
        }
        $items = [];
        foreach ($trail as $i => $p) {
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $p === $page ? $this->shareTitle($p) : $p->menuLabel,
                'item' => $base . $this->site->path($p->id, $lang)];
        }
        $crumbs = ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
        $article = $this->article($page, $base);
        return $article === null ? ['@context' => 'https://schema.org'] + $crumbs
            : ['@context' => 'https://schema.org', '@graph' => [$crumbs, $article]];
    }

    /**
     * Article data for an entry page of a collection with "schema": "Article" (or NewsArticle, BlogPosting):
     * headline, description, date (the collection's date field), image (the share image), author and publisher.
     * The author is the entry linked by an "author" field when there is one, else the site's organisation.
     */
    public function article(Page $page, string $base): ?array
    {
        $col = $this->articleCollection($page);
        if ($col === null) {
            return null;
        }
        $url = $base . $this->site->path($page->id, $page->lang);
        $org = ['@type' => 'Organization', 'name' => $this->siteName($page->lang), 'url' => "$base/"];
        $logo = (string) $this->config()['logo'];
        if ($logo !== '') {
            $org['logo'] = self::absolute($base, $logo);
        }
        $doc = ['@type' => $col->schema, '@id' => "$url#article", 'headline' => mb_substr($this->shareTitle($page), 0, 110),
            'url' => $url, 'mainEntityOfPage' => $url, 'inLanguage' => $page->lang];
        if (trim($page->description) !== '') {
            $doc['description'] = trim($page->description);
        }
        $field = $col->dateField();
        $date = $field !== null ? $page->fields[$field] ?? null : null;
        if (is_string($date) && Fields::validDate(substr($date, 0, 10))) {
            $doc['datePublished'] = $date;
        }
        if (($img = $this->shareImage($page)) !== null) {
            $doc['image'] = self::absolute($base, $img['src']);
        }
        $doc['author'] = $org;
        $authorDef = $col->fields->defs['author'] ?? null;
        $authorId = $page->fields['author'] ?? null;
        if (($authorDef['type'] ?? '') === 'entry' && is_string($authorId)
            && ($person = $this->site->collections()->entry((string) $authorDef['collection'], $authorId, $page->lang)) !== null) {
            $doc['author'] = ['@type' => 'Person', 'name' => $person->title];
            if (($p = $this->site->entryPage($person)) !== null) {
                $doc['author']['url'] = $base . $this->site->path($p->id, $p->lang);
            }
        }
        $doc['publisher'] = $org;
        return $doc;
    }

    /** The collection of an entry page whose collection sets "schema" (so the page is an article), else null. */
    public function articleCollection(Page $page): ?Collection
    {
        if ($page->kind !== Page::KIND_ENTRY) {
            return null;
        }
        $col = $this->site->collections()->collection(explode('/', $page->id, 2)[0]);
        return $col?->schema !== null ? $col : null;
    }

    public static function absolute(string $base, string $url): string
    {
        return preg_match('#^https?://#', $url) ? $url : $base . '/' . ltrim($url, '/');
    }

    /** JSON for a <script type="application/ld+json"> block: < > & are escaped, so it can't close the tag. */
    public static function encodeJsonLd(array $doc): string
    {
        return json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }
}
