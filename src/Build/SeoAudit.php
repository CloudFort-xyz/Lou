<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\Content\Page;
use Lou\Content\Seo;
use Lou\Content\Site;

/**
 * Search engine checks on the rendered pages of a build. They are suggestions, not errors: the build and
 * publishing go ahead, and the results are listed separately from the build warnings (CLI, Review,
 * build_preview).
 *
 * Per page: title and description present and not too long, exactly one <h1>, alt texts on images,
 * internal links that lead somewhere, image files that aren't huge, a usable share image.
 * Across pages: duplicate titles and descriptions within a language.
 */
final class SeoAudit
{
    public const TITLE_MAX = 60;
    public const DESCRIPTION_MIN = 50;
    public const DESCRIPTION_MAX = 160;
    public const IMAGE_MAX_KB = 400;

    /** @var list<string> */
    private array $issues = [];
    /** @var array<string, array<string, list<string>>> lang => title => page ids */
    private array $titles = [];
    /** @var array<string, array<string, list<string>>> lang => description => page ids */
    private array $descriptions = [];
    /** @var array<string, true> */
    private array $known = [];
    /** @var list<string> pages whose <title> isn't the pattern's */
    private array $patternMissed = [];
    private int $withoutShareImage = 0;
    private bool $siteImageChecked = false;
    /** @var array<string, true> big images already reported */
    private array $bigImages = [];
    private readonly Seo $seo;

    /**
     * @param list<string> $paths       every live page path and redirect source (root-relative)
     * @param string       $urlPrefix   preview builds: the sub-path links start with
     */
    public function __construct(private readonly Site $site, array $paths, private readonly string $urlPrefix = '')
    {
        $this->seo = new Seo($site);
        foreach ($paths as $p) {
            $this->known[$p] = true;
        }
    }

    /** What the checks found so far, for a build in parts (Builder::export()). @return array<string, mixed> */
    public function exportState(): array
    {
        return ['issues' => $this->issues, 'titles' => $this->titles, 'descriptions' => $this->descriptions, 'patternMissed' => $this->patternMissed,
            'withoutShareImage' => $this->withoutShareImage, 'siteImageChecked' => $this->siteImageChecked, 'bigImages' => $this->bigImages];
    }

    /** @param array<string, mixed> $state from exportState() */
    public function importState(array $state): void
    {
        $this->issues = $state['issues'] ?? [];
        $this->titles = $state['titles'] ?? [];
        $this->descriptions = $state['descriptions'] ?? [];
        $this->patternMissed = $state['patternMissed'] ?? [];
        $this->withoutShareImage = (int) ($state['withoutShareImage'] ?? 0);
        $this->siteImageChecked = (bool) ($state['siteImageChecked'] ?? false);
        $this->bigImages = $state['bigImages'] ?? [];
    }

    public function page(Page $page, string $html): void
    {
        if ($page->isSpecial()) {
            return;
        }
        $label = "{$page->id} ({$page->lang})";
        $indexed = !$this->seo->noindex($page);

        if ($indexed) {
            $title = $this->seo->title($page);
            if (trim($title) === '') {
                $this->issues[] = "$label: the page has no title";
            } elseif (($len = mb_strlen($this->seo->shareTitle($page))) > self::TITLE_MAX) {
                // the page's own part: a site name the pattern adds may be cut off in results, that's fine
                $this->issues[] = "$label: the title is $len characters long, search results show about " . self::TITLE_MAX
                    . ' (shorten it, or set a shorter search engine title)';
            }
            $this->titles[$page->lang][mb_strtolower($title)][] = $page->id;

            $desc = trim($page->description);
            if ($desc === '') {
                $this->issues[] = "$label: the page has no description for search engines";
            } else {
                $len = mb_strlen($desc);
                if ($len > self::DESCRIPTION_MAX) {
                    $this->issues[] = "$label: the description is $len characters long, search results show about " . self::DESCRIPTION_MAX;
                } elseif ($len < self::DESCRIPTION_MIN) {
                    $this->issues[] = "$label: the description is only $len characters long, aim for " . self::DESCRIPTION_MIN . '–' . self::DESCRIPTION_MAX;
                }
                $this->descriptions[$page->lang][mb_strtolower($desc)][] = $page->id;
            }

            if (preg_match('#<title>(.*?)</title>#is', $html, $m) && html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $title) {
                $this->patternMissed[] = $label;
            }
            if ($this->seo->enabled('social_tags')) {
                $img = $this->seo->shareImage($page);
                if ($img === null) {
                    $this->withoutShareImage++;
                } elseif ($img['from'] === 'page') {
                    $this->checkShareImage($label, $img['src']);
                } elseif ($img['from'] === 'site' && !$this->siteImageChecked) {
                    $this->siteImageChecked = true;
                    $this->checkShareImage('seo.share_image in site/config.php', $img['src']);
                }
            }
        }

        $h1 = preg_match_all('#<h1[\s>]#i', $html);
        if ($h1 === 0) {
            $this->issues[] = "$label: the page has no main heading (<h1>)";
        } elseif ($h1 > 1) {
            $this->issues[] = "$label: the page has $h1 main headings (<h1>), it should have one";
        }

        foreach (Seo::imageFields($page->fields) as $path => $img) {
            if (trim((string) ($img['alt'] ?? '')) === '') {
                $this->issues[] = "$label: image '$path' has no description (alt text)";
            }
        }
        preg_match_all('#<img\b[^>]*>#i', $html, $imgs);
        foreach ($imgs[0] as $tag) {
            if (!preg_match('#\salt\s*=#i', $tag)) {
                $this->issues[] = "$label: an image has no alt attribute: " . mb_substr($tag, 0, 120);
            }
            if (preg_match('#\ssrc\s*=\s*"([^"]*)"#i', $tag, $m)) {
                $this->checkImageSize($label, $this->local(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            }
        }

        preg_match_all('#<a\b[^>]*?\shref\s*=\s*"([^"]*)"#i', $html, $links);
        $reported = [];
        foreach ($links[1] as $href) {
            $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $path = $this->local($href);
            if ($path === null || isset($reported[$path]) || $this->resolves($path)) {
                continue;
            }
            $reported[$path] = true;
            $this->issues[] = "$label: links to $path, which doesn't exist";
        }
    }

    /** @return list<string> */
    public function finish(): array
    {
        foreach (['title' => $this->titles, 'description' => $this->descriptions] as $what => $byLang) {
            foreach ($byLang as $lang => $values) {
                foreach ($values as $ids) {
                    if (count($ids) > 1) {
                        $this->issues[] = "Pages '" . implode("', '", $ids) . "' ($lang) have the same $what";
                    }
                }
            }
        }
        if ($this->patternMissed) {
            $this->issues[] = count($this->patternMissed) . ' page(s), e.g. ' . $this->patternMissed[0]
                . ', print a <title> without the title pattern: use <?= $v->head() ?> (or $v->metaTitle()) in the layout';
        }
        if ($this->withoutShareImage > 0) {
            $this->issues[] = "{$this->withoutShareImage} page(s) have no share image for social networks: set seo.share_image in site/config.php "
                . '(a JPEG or PNG of about 1200×630) or give the pages an image';
        }
        return $this->issues;
    }

    /** Root-relative path of a link or image on this site, without preview prefix, query and fragment; null if external. */
    private function local(string $url): ?string
    {
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return null;
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($this->urlPrefix !== '' && str_starts_with($path, $this->urlPrefix . '/')) {
            $path = substr($path, strlen($this->urlPrefix));
        }
        return rawurldecode($path);
    }

    private function resolves(string $path): bool
    {
        $endpoint = $this->site->app->endpoint();
        if (isset($this->known[$path]) || $path === '/sitemap.xml' || $path === '/robots.txt'
            || $path === $endpoint || str_starts_with($path, $endpoint . '/')) {
            return true;
        }
        if (str_starts_with($path, '/assets/')) {
            return $this->seo->assetFile($path) !== null;
        }
        return isset($this->known[rtrim($path, '/') . '/']);
    }

    private function checkImageSize(string $label, ?string $path): void
    {
        if ($path === null || isset($this->bigImages[$path]) || ($file = $this->seo->assetFile($path)) === null) {
            return;
        }
        $kb = (int) ceil((int) filesize($file) / 1024);
        if ($kb > self::IMAGE_MAX_KB) {
            $this->bigImages[$path] = true;
            $this->issues[] = "$label: image $path is $kb KB, which slows the page down (keep images under " . self::IMAGE_MAX_KB . ' KB)';
        }
    }

    private function checkShareImage(string $label, string $src): void
    {
        if (preg_match('#^https?://#', $src)) {
            return;
        }
        if ($this->seo->assetFile($src) === null) {
            $this->issues[] = "$label: the share image $src doesn't exist";
        } elseif (!Seo::shareFormat($src)) {
            $this->issues[] = "$label: the share image $src is not a JPEG, PNG, WebP or GIF, social networks won't show it";
        }
    }
}
