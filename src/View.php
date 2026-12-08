<?php

declare(strict_types=1);

namespace Lou;

use Lou\Build\Feeds;
use Lou\Build\SearchIndex;
use Lou\Captcha\ProofOfWork;
use Lou\Captcha\Protection;
use Lou\Content\Embeds;
use Lou\Content\Entry;
use Lou\Content\Fields;
use Lou\Content\Page;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Content\Term;
use Lou\Content\Visibility;
use Lou\Support\Arr;
use Lou\Support\Html;

/**
 * The $v helper available in every template. Output helpers escape by default.
 *
 * Templates run only at build time. Nothing here is executed per request.
 */
final class View
{
    public const MODE_LIVE = 'live';
    public const MODE_PREVIEW = 'preview'; // clean preview (shareable links)
    public const MODE_EDIT = 'edit';       // admin editor preview: adds data-lou-field markers

    private ?string $layout = null;
    private bool $needsFormsJs = false;
    private bool $needsCaptchaJs = false;
    private bool $needsSearchJs = false;
    private bool $needsEmbedJs = false;
    private int $searchBoxes = 0;
    private string $content = '';
    /** @var array<string, string> */
    private array $assetHashes = [];
    private ?Seo $seo = null;

    public function __construct(
        public readonly Site $site,
        public readonly Page $page,
        public readonly string $mode = self::MODE_LIVE,
    ) {
    }

    // ------------------------------------------------------------ rendering

    public function render(): string
    {
        $html = $this->renderFile($this->page->template, []);
        // a template may call $v->layout('x'); layouts may themselves use a layout
        $guard = 0;
        while ($this->layout !== null) {
            if (++$guard > 5) {
                throw new LouException('Layout nesting too deep');
            }
            $name = $this->layout;
            $this->layout = null;
            $this->content = $html;
            $html = $this->renderFile($name, []);
        }
        // Admin → Theme → Custom CSS comes after the theme's stylesheets, whatever the layout looks like
        return \Lou\Build\CustomCss::inject($html, $this->site->app->siteDir, $this->site->urlPrefix);
    }

    /** Wrap this template's output in the named layout. */
    public function layout(string $name): void
    {
        $this->layout = $name;
    }

    /** The wrapped template's output, for use inside a layout. */
    public function content(): string
    {
        return $this->content;
    }

    /** @param array<string, mixed> $vars available in the partial as variables */
    public function partial(string $name, array $vars = []): string
    {
        return $this->renderFile('partials/' . $name, $vars);
    }

    private function renderFile(string $name, array $vars): string
    {
        if (!preg_match('#^[a-z0-9_\-]+(/[a-z0-9_\-]+)?$#', $name)) {
            throw new LouException("Invalid template name '$name'");
        }
        $file = $this->site->app->siteDir . "/templates/$name.php";
        if (!is_file($file)) {
            throw new LouException("Template not found: templates/$name.php");
        }
        $v = $this;
        $render = static function (string $__file, array $__vars) use ($v): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                require $__file;
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };
        return $render($file, $vars);
    }

    // ------------------------------------------------------------ page fields

    /** Raw field value (no escaping). Use for logic, not for output. */
    public function field(string $path, mixed $default = null): mixed
    {
        return Arr::get($this->page->fields, $path, $default);
    }

    public function has(string $path): bool
    {
        $v = $this->field($path);
        return $v !== null && $v !== '' && $v !== [];
    }

    /** Escaped plain text. */
    public function text(string $path, string $default = ''): string
    {
        $v = $this->field($path, $default);
        return Html::escape(is_scalar($v) ? (string) $v : $default);
    }

    /** Sanitised rich text (allow-listed tags only). */
    public function html(string $path): string
    {
        $v = $this->field($path, '');
        return $this->pageLinks(Html::sanitise(is_string($v) ? $v : ''), $path);
    }

    /**
     * Links to pages by id in rich text (href="page:contact") get the page's address in this page's language. A link to a
     * page that doesn't exist (here) loses its address and becomes a build warning. In the editor the id stays on the
     * link (data-lou-page), so saving the text keeps the page link instead of an address.
     */
    private function pageLinks(string $html, string $path): string
    {
        if (!str_contains($html, 'href="page:')) {
            return $html;
        }
        return (string) preg_replace_callback('/ href="(page:[^"]*)"/', function (array $m) use ($path): string {
            if (!preg_match(Html::PAGE_LINK, html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $p)) {
                return $m[0];
            }
            $lang = $this->page->lang;
            $edit = $this->mode === self::MODE_EDIT ? ' data-lou-page="' . Html::escape($p[1] . ($p[2] ?? '')) . '"' : '';
            if ($this->site->page($p[1], $lang) === null) {
                $this->site->warn("Page '{$this->page->id}' ($lang): the text in '$path' links to page '{$p[1]}', which doesn't exist in this language, so the link was left out");
                return $edit !== '' ? ' href="#"' . $edit : '';
            }
            return ' href="' . Html::escape($this->site->url($p[1], $lang) . ($p[2] ?? '')) . '"' . $edit;
        }, $html);
    }

    /** Unescaped output. Avoid. Flagged in reviews of LLM changes. */
    public function raw(string $path): string
    {
        $v = $this->field($path, '');
        return is_scalar($v) ? (string) $v : '';
    }

    /** Marks an element as inline-editable. Prints nothing in live builds. */
    /**
     * Marks an element as inline-editable. Prints nothing in live builds.
     * $type: 'text' (plain text), 'html' (rich text, use with $v->html()) or 'image' (set by $v->image()).
     */
    public function editable(string $path, string $type = 'text', string $ratio = ''): string
    {
        if (!in_array($type, ['text', 'html', 'image'], true)) {
            throw new LouException("Unknown editable type '$type'");
        }
        $ratio = $this->ratio($ratio);
        if ($this->mode !== self::MODE_EDIT) {
            return '';
        }
        return ' data-lou-field="' . Html::escape($path) . '"' . ($type !== 'text' ? ' data-lou-type="' . $type . '"' : '')
            . ($ratio !== '' ? ' data-lou-ratio="' . $ratio . '"' : '');
    }

    /**
     * An image shape for the editor ("16:9"): the image dialog offers a crop to it. Without one, the editor measures the
     * picture on the page. Checked in every build, so a typo shows up before an editor meets it.
     */
    private function ratio(string $ratio): string
    {
        if ($ratio !== '' && !preg_match(\Lou\Content\Fields::RATIO_RE, $ratio)) {
            throw new LouException("Image ratio '$ratio': expected width:height, such as '16:9' or '1:1'");
        }
        return $ratio;
    }

    /**
     * Marks an element as one item of a list field ("features.$i"), so editors can duplicate,
     * delete and move it. Only items of lists that already exist in the content can be changed.
     * Prints nothing in live builds.
     */
    public function item(string $path): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)*\.\d+$/', $path)) {
            throw new LouException("\$v->item('$path'): expected the path of a list item, e.g. \"features.\$i\"");
        }
        if ($this->mode !== self::MODE_EDIT) {
            return '';
        }
        return ' data-lou-item="' . Html::escape($path) . '"';
    }

    /**
     * <img> from an image field ({src, alt}). $ratio ("16:9"): the shape the design shows it at, so the editor offers a crop
     * to it (without it, the editor measures the picture on the page).
     */
    public function image(string $path, string $class = '', bool $lazy = true, string $ratio = ''): string
    {
        $img = $this->field($path);
        if (!is_array($img) || empty($img['src'])) {
            $this->ratio($ratio);
            return '';
        }
        return $this->imgTag($img, $class, $lazy) . $this->editable($path, 'image', $ratio) . $this->editSrc($img) . '>';
    }

    /** In the editor: the image's address as content holds it, so the image dialog can crop the current picture. */
    private function editSrc(array $img): string
    {
        return $this->mode === self::MODE_EDIT ? ' data-lou-src="' . Html::escape((string) $img['src']) . '"' : '';
    }

    /** Sanitised markup of an HTML field (type "html"): the wider allow-list, still without scripts, styles or frames. */
    public function markup(string $path): string
    {
        $v = $this->field($path, '');
        return $this->pageLinks(Html::markup(is_string($v) ? $v : ''), $path);
    }

    /**
     * <video> from a video field ({src, poster?, width?, height?}): the browser's own player, with a link to the file
     * for browsers that can't play it. Nothing plays by itself.
     */
    public function video(string $path, string $class = ''): string
    {
        $v = $this->field($path);
        if (!is_array($v) || !is_string($v['src'] ?? null) || $v['src'] === '') {
            return '';
        }
        $src = $this->assetUrl($v['src']);
        $ext = strtolower(pathinfo((string) parse_url($v['src'], PHP_URL_PATH), PATHINFO_EXTENSION));
        $type = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg', 'mov' => 'video/quicktime'][$ext] ?? '';
        $attrs = ' controls preload="metadata" playsinline';
        if (is_array($v['poster'] ?? null) && is_string($v['poster']['src'] ?? null) && $v['poster']['src'] !== '') {
            $attrs .= ' poster="' . Html::escape($this->assetUrl($v['poster']['src'])) . '"';
        }
        $w = $v['width'] ?? $v['poster']['width'] ?? null;
        $h = $v['height'] ?? $v['poster']['height'] ?? null;
        if (is_int($w) && is_int($h)) {
            $attrs .= ' width="' . $w . '" height="' . $h . '"';
        }
        $attrs .= $class !== '' ? ' class="' . Html::escape($class) . '"' : '';
        return '<video' . $attrs . '><source src="' . Html::escape($src) . '"' . ($type !== '' ? ' type="' . $type . '"' : '') . '>'
            . '<a href="' . Html::escape($src) . '">' . Html::escape(basename((string) parse_url($v['src'], PHP_URL_PATH))) . '</a></video>';
    }

    /**
     * A link to the file of a file field ({src, label?}). The text is $text, else the field's label, else the file name.
     * Show the type and size next to it with fileSize() and fileType().
     */
    public function file(string $path, string $class = '', string $text = ''): string
    {
        $v = $this->field($path);
        if (!is_array($v) || !is_string($v['src'] ?? null) || $v['src'] === '') {
            return '';
        }
        $label = $text !== '' ? $text : (is_string($v['label'] ?? null) && $v['label'] !== '' ? $v['label']
            : basename((string) parse_url($v['src'], PHP_URL_PATH)));
        return '<a href="' . Html::escape($this->assetUrl($v['src'])) . '"' . ($class !== '' ? ' class="' . Html::escape($class) . '"' : '')
            . '>' . Html::escape($label) . '</a>';
    }

    /** The size of a file field's file, such as "1.4 MB" ("1,4 MB" in languages with a decimal comma). Empty if unknown. */
    public function fileSize(string $path): string
    {
        $v = $this->field($path);
        if (!is_array($v) || !is_string($v['src'] ?? null)) {
            return '';
        }
        $bytes = is_int($v['size'] ?? null) ? $v['size'] : null;
        $file = $this->site->app->siteDir . (string) parse_url($v['src'], PHP_URL_PATH);
        if ($bytes === null && str_starts_with($v['src'], '/assets/') && !str_contains($v['src'], '..') && is_file($file)) {
            $bytes = (int) filesize($file);
        }
        if ($bytes === null) {
            return '';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $n = (float) $bytes;
        $i = 0;
        while ($n >= 1024 && $i < 3) {
            $n /= 1024;
            $i++;
        }
        $point = in_array($this->page->lang, ['en', 'ja', 'zh', 'ko', 'he', 'th', 'ga', 'mt'], true) ? '.' : ',';
        return Html::escape(number_format($n, $i === 0 || $n >= 100 ? 0 : 1, $point, '') . ' ' . $units[$i]);
    }

    /** The type of a file field's file in capitals, such as "PDF". */
    public function fileType(string $path): string
    {
        $v = $this->field($path);
        return is_array($v) && is_string($v['src'] ?? null)
            ? Html::escape(strtoupper(pathinfo((string) parse_url($v['src'], PHP_URL_PATH), PATHINFO_EXTENSION))) : '';
    }

    /**
     * An embedded player from an oembed field ({url, title?}, or just the address): a link to the video or track with
     * its thumbnail and title, which embed.js turns into the provider's player on click. Nothing is loaded from the
     * provider before that. Style it with .embed, .embed-link, .embed-play and .embed-frame (the player).
     */
    public function embed(string $path, string $class = ''): string
    {
        $v = $this->field($path);
        $v = is_string($v) ? ['url' => $v] : $v;
        if (!is_array($v) || !is_string($v['url'] ?? null) || ($embed = Embeds::parse($v['url'])) === null) {
            return '';
        }
        $info = $this->site->embeds()->info($embed);
        $title = is_string($v['title'] ?? null) && trim($v['title']) !== '' ? trim($v['title'])
            : ($info['title'] !== '' ? $info['title'] : Embeds::PROVIDERS[$embed['provider']]['name']);
        $this->needsEmbedJs = true;
        $img = '';
        if ($info['thumb'] !== null) {
            $img = '<img src="' . Html::escape($this->assetUrl('/assets/embeds/' . $info['thumb']['name'])) . '" alt=""'
                . ($info['thumb']['width'] > 0 ? ' width="' . $info['thumb']['width'] . '" height="' . $info['thumb']['height'] . '"' : '')
                . ' loading="lazy" decoding="async">';
        }
        return '<figure class="embed embed-' . $embed['provider'] . ($class !== '' ? ' ' . Html::escape($class) : '') . '">'
            . '<a class="embed-link" href="' . Html::escape($embed['page']) . '" data-embed="' . Html::escape($embed['frame']) . '"'
            . ' data-embed-title="' . Html::escape($title) . '" data-embed-width="' . $info['width'] . '" data-embed-height="' . $info['height'] . '">'
            . $img . '<span class="embed-play">' . Html::escape($title) . '</span></a></figure>';
    }

    /** "<img …" without the closing ">", so callers can add the editor's attributes. */
    private function imgTag(array $img, string $class, bool $lazy): string
    {
        $attrs = [
            'src' => $this->assetUrl((string) $img['src']),
            'alt' => (string) ($img['alt'] ?? ''),
        ];
        if (isset($img['width'], $img['height'])) {
            $attrs['width'] = (string) (int) $img['width'];
            $attrs['height'] = (string) (int) $img['height'];
        }
        if ($class !== '') {
            $attrs['class'] = $class;
        }
        if ($lazy) {
            $attrs['loading'] = 'lazy';
            $attrs['decoding'] = 'async';
        }
        $out = '<img';
        foreach ($attrs as $k => $val) {
            $out .= ' ' . $k . '="' . Html::escape($val) . '"';
        }
        return $out;
    }

    // ------------------------------------------------------------ forms

    /**
     * Hidden fields every form needs (form id, language, token slot, honeypot). Use inside <form{formAttrs}>.
     * The honeypot is hidden with the hidden attribute, so it needs no CSS.
     */
    public function formFields(string $formId): string
    {
        if (!isset($this->site->app->config['forms'][$formId])) {
            throw new LouException("Template uses unknown form '$formId' (define it under 'forms' in site/config.php)");
        }
        $this->needsFormsJs = true;
        $pow = '';
        if ($this->protection()->formCaptcha($formId) === 'builtin') {
            // the built-in spam check needs no widget: forms.js fills this in while the visitor types
            $this->needsCaptchaJs = true;
            $pow = '<input type="hidden" name="' . ProofOfWork::FIELD . '" value="">';
        }
        return '<input type="hidden" name="form" value="' . Html::escape($formId) . '">'
            . '<input type="hidden" name="lang" value="' . Html::escape($this->page->lang) . '">'
            . '<input type="hidden" name="_token" value="">' . $pow
            . '<div hidden><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
    }

    private function protection(): Protection
    {
        return new Protection($this->site->app);
    }

    /**
     * Captcha widget for the form, if an outside one (Turnstile, reCAPTCHA) is set for it. Prints nothing otherwise: the
     * built-in check has no widget (formFields() adds its field). Templates call it in every form, so the admin can
     * switch a form's check on Settings → Spam protection without a template change.
     */
    public function captcha(string $formId): string
    {
        $type = $this->protection()->formCaptcha($formId);
        if ($type === null || $type === 'builtin') {
            return '';
        }
        $key = $this->protection()->siteKey($type);
        if ($key === '') {
            throw new LouException("Form '$formId' uses captcha '$type' but its site key is not set (Settings → Spam protection, or captcha.$type.site_key in site/config.php)");
        }
        $this->needsFormsJs = true;
        return match ($type) {
            'turnstile' => '<div class="cf-turnstile" data-sitekey="' . Html::escape($key) . '" data-language="' . Html::escape($this->page->lang) . '"></div>'
                . '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>',
            'recaptcha' => '<input type="hidden" name="g-recaptcha-response" value="">'
                . '<script src="https://www.google.com/recaptcha/api.js?render=' . rawurlencode($key) . '" async defer></script>',
            default     => throw new LouException("Unknown captcha '$type'"),
        };
    }

    /** Attributes for the <form> tag: method, action and data hooks for forms.js. */
    public function formAttrs(string $formId): string
    {
        $attrs = ' method="post" action="' . Html::escape($this->site->app->endpoint('submit')) . '" data-form';
        if ($this->protection()->formCaptcha($formId) === 'recaptcha') {
            $attrs .= ' data-recaptcha="' . Html::escape($this->protection()->siteKey('recaptcha')) . '"';
        }
        return $attrs;
    }

    /**
     * Script tags needed by the page: forms.js only on pages with forms, search.js only on pages with a search box or
     * results. Call at the end of the layout.
     */
    public function scripts(): string
    {
        $out = '';
        if ($this->needsFormsJs) {
            $out .= $this->needsCaptchaJs ? '<script src="' . Html::escape($this->site->app->endpoint('captcha.js')) . '" defer></script>' : '';
            $out .= '<script src="' . Html::escape($this->site->app->endpoint('forms.js')) . '" defer></script>';
        }
        if ($this->needsSearchJs) {
            $out .= '<script src="' . Html::escape($this->site->app->endpoint('search.js')) . '" defer></script>';
        }
        if ($this->needsEmbedJs) {
            $out .= '<script src="' . Html::escape($this->site->app->endpoint('embed.js')) . '" defer></script>';
        }
        return $out;
    }

    // ------------------------------------------------------------ search

    /**
     * The site search box (SPEC 6.4): a form with a combobox that search.js fills with results as the visitor types.
     * Nothing is downloaded until the box is used. With a page that uses the "search" template, Enter opens it with
     * all results; without one, Enter opens the highlighted (or first) result. Texts: search.* strings.
     */
    public function search(): string
    {
        $this->needsSearchJs = true;
        $s = SearchIndex::strings($this->site, $this->page->lang);
        $id = 'search-' . ++$this->searchBoxes;
        $results = $this->searchPageUrl();
        return '<form class="search" role="search" method="get"' . ($results !== '' ? ' action="' . Html::escape($results) . '"' : '')
            . $this->searchData() . ">\n"
            . '  <label class="search__label" for="' . $id . '">' . Html::escape($s['label']) . "</label>\n"
            . '  <input class="search__input" id="' . $id . '" name="q" type="search" autocomplete="off" spellcheck="false"'
            . ' role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="' . $id . "-list\">\n"
            . '  <button class="search__submit" type="submit">' . Html::escape($s['submit']) . "</button>\n"
            . '  <ul class="search__list" id="' . $id . '-list" role="listbox" aria-label="' . Html::escape($s['label']) . "\" hidden></ul>\n"
            . "  <p class=\"search__status\" aria-live=\"polite\"></p>\n</form>";
    }

    /**
     * All results for ?q=, for a page with the "search" template (left out of the index itself). search.js fills the
     * list; without JavaScript the page says that search needs it.
     */
    public function searchResults(): string
    {
        $this->needsSearchJs = true;
        $s = SearchIndex::strings($this->site, $this->page->lang);
        return '<div class="search-results" data-search-results' . $this->searchData() . ">\n"
            . "  <p class=\"search-results__status\" role=\"status\"></p>\n"
            . "  <ol class=\"search-results__list\"></ol>\n"
            . '  <noscript><p>' . Html::escape($s['nojs']) . "</p></noscript>\n</div>";
    }

    /** data-* attributes search.js reads: the index (filled in by the builder) and the texts it shows. */
    private function searchData(): string
    {
        $out = ' data-search="' . SearchIndex::marker($this->page->lang) . '"';
        foreach (SearchIndex::strings($this->site, $this->page->lang) as $key => $text) {
            if (!in_array($key, ['label', 'submit', 'nojs'], true)) {
                $out .= ' data-' . str_replace('_', '-', $key) . '="' . Html::escape($text) . '"';
            }
        }
        return $out;
    }

    /** URL of the first page in this language that uses the "search" template, or ''. */
    private function searchPageUrl(): string
    {
        foreach ($this->site->allPages() as $p) {
            if ($p->lang === $this->page->lang && $p->template === 'search') {
                return $this->site->url($p->id, $p->lang);
            }
        }
        return '';
    }

    // ------------------------------------------------------------ site-wide

    public function lang(): string
    {
        return $this->page->lang;
    }

    public function title(): string
    {
        return Html::escape($this->page->title);
    }

    public function description(): string
    {
        return Html::escape($this->page->description);
    }

    /** The <title> text: the page's seo_title, else the site's title pattern ("{page} | {site}"). Escaped. */
    public function metaTitle(): string
    {
        return Html::escape($this->seo()->title($this->page));
    }

    /**
     * Everything search engines and social networks read, for the layout's <head>: <title>, meta description,
     * canonical and hreflang links, robots rule, Open Graph/Twitter tags and structured data.
     */
    public function head(): string
    {
        $out = '<title>' . $this->metaTitle() . "</title>\n";
        if (trim($this->page->description) !== '') {
            $out .= '<meta name="description" content="' . $this->description() . "\">\n";
        }
        return $out . $this->seoLinks();
    }

    /** Search engine settings and data for this site (see Content\Seo). Private: templates use the helpers above. */
    private function seo(): Seo
    {
        return $this->seo ??= new Seo($this->site);
    }

    /** Escape any string. */
    public function e(mixed $s): string
    {
        return Html::escape((string) $s);
    }

    /** Global content for the current language (site/content/site/<lang>.json), escaped. */
    public function global(string $path, string $default = ''): string
    {
        $v = Arr::get($this->site->globals($this->page->lang), $path, $default);
        return Html::escape(is_scalar($v) ? (string) $v : $default);
    }

    /**
     * Marks an element that shows a Site details text ($v->global('footer')) as inline-editable.
     * In the editor, clicking it edits the shared text, which changes on every page. Prints nothing in live builds.
     * Only plain text values of content/site/<lang>.json, at the top level or one level down (e.g. 'social.facebook').
     */
    public function editableGlobal(string $path): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)?$/', $path)) {
            throw new LouException("\$v->editableGlobal('$path'): expected a key of the site details, e.g. 'footer' or 'social.facebook'");
        }
        if ($this->mode !== self::MODE_EDIT) {
            return '';
        }
        return ' data-lou-field="site:' . Html::escape($path) . '" data-lou-site="1"';
    }

    /** Whether a Site details value exists and isn't empty (e.g. to show a logo image or the company name instead). */
    public function hasGlobal(string $path): bool
    {
        $v = Arr::get($this->site->globals($this->page->lang), $path);
        return $v !== null && $v !== '' && $v !== [] && (!is_array($v) || !array_key_exists('src', $v) || (string) $v['src'] !== '');
    }

    /**
     * <img> from a Site details image ({src, alt, width?, height?} in content/site/<lang>.json), such as the logo.
     * Editors can replace it from Site details or by clicking it in the editor; the new file is used in every language.
     * Not lazy by default: shared images usually sit in the header.
     */
    public function globalImage(string $path, string $class = '', bool $lazy = false, string $ratio = ''): string
    {
        $img = Arr::get($this->site->globals($this->page->lang), $path);
        $ratio = $this->ratio($ratio);
        if (!is_array($img) || empty($img['src'])) {
            return '';
        }
        return $this->imgTag($img, $class, $lazy) . ($this->mode === self::MODE_EDIT
            ? ' data-lou-field="site:' . Html::escape($path) . '" data-lou-type="image" data-lou-site="1"'
                . ($ratio !== '' ? ' data-lou-ratio="' . $ratio . '"' : '') . $this->editSrc($img) . '>' : '>');
    }

    /** UI string (site/content/strings/<lang>.json), escaped. {name} placeholders are replaced. */
    public function t(string $key, array $replace = []): string
    {
        $s = $this->site->string($this->page->lang, $key) ?? $key;
        foreach ($replace as $k => $val) {
            $s = str_replace('{' . $k . '}', (string) $val, $s);
        }
        return Html::escape($s);
    }

    /**
     * URL of a page by id, in the current (or given) language. Fails the build if it doesn't exist. A hidden page's
     * address still works (it redirects to the parent page), and Review lists the link.
     */
    public function url(string $pageId, ?string $lang = null): string
    {
        $this->site->noteLink($this->page, $pageId, $lang ?? $this->page->lang);
        return Html::escape($this->site->url($pageId, $lang ?? $this->page->lang));
    }

    /** Absolute URL (needs base_url), for canonical/hreflang/og tags. */
    public function absoluteUrl(string $pageId, ?string $lang = null): string
    {
        $base = rtrim((string) $this->site->app->config['base_url'], '/');
        return Html::escape($base . $this->site->path($pageId, $lang ?? $this->page->lang));
    }

    /** URL of a file in site/assets with a content hash for cache busting. */
    public function asset(string $path): string
    {
        return Html::escape($this->assetUrl('/assets/' . ltrim($path, '/')));
    }

    private function assetUrl(string $url): string
    {
        if (!str_starts_with($url, '/assets/')) {
            return $url; // external or absolute URL
        }
        $prefix = $this->site->urlPrefix;
        if (!isset($this->assetHashes[$url])) {
            $file = $this->site->app->siteDir . $url;
            $this->assetHashes[$url] = is_file($file) ? substr(md5_file($file) ?: '', 0, 8) : '';
        }
        return $prefix . ($this->assetHashes[$url] !== '' ? $url . '?v=' . $this->assetHashes[$url] : $url);
    }

    /**
     * Menu items for the current language, with escaped label/url and an active flag.
     * Pages that don't exist in this language, and unlisted or hidden ones, are skipped (they keep their place in
     * menu.json, so showing them again puts them back).
     *
     * @return list<array{label: string, url: string, active: bool, children: list<array>}>
     */
    public function menu(): array
    {
        $build = function (array $items) use (&$build): array {
            $out = [];
            foreach ($items as $item) {
                $page = $this->site->page($item['page'], $this->page->lang);
                if ($page === null || !$page->isListed()) {
                    continue;
                }
                $out[] = [
                    'label'    => Html::escape($page->menuLabel),
                    'url'      => Html::escape($this->site->url($page->id, $page->lang)),
                    'active'   => $page->id === $this->page->id,
                    'children' => $build($item['children']),
                ];
            }
            return $out;
        };
        return $build($this->site->menu());
    }

    /**
     * Child pages of $parentId (default: this page) in the current language, for listings such as job ads.
     * Unlisted and hidden pages are left out.
     * Sorted by the page's "order" (lower first, default 0), then title. Label, url and description are
     * escaped; "fields" is the raw field data (escape it with $v->e() when printing).
     *
     * @return list<array{id: string, title: string, label: string, url: string, description: string, fields: array<string, mixed>}>
     */
    public function children(?string $parentId = null): array
    {
        $parentId ??= $this->page->id;
        $lang = $this->page->lang;
        $pages = array_values(array_filter($this->site->allPages(),
            fn (Page $p) => $p->lang === $lang && $p->parent === $parentId && $p->kind === Page::KIND_PAGE && $p->isListed()));
        usort($pages, fn (Page $a, Page $b) => [(int) ($a->data['order'] ?? 0), $a->title] <=> [(int) ($b->data['order'] ?? 0), $b->title]);
        return array_map(fn (Page $p) => [
            'id'          => $p->id,
            'title'       => Html::escape($p->title),
            'label'       => Html::escape($p->menuLabel),
            'url'         => Html::escape($this->site->url($p->id, $lang)),
            'description' => Html::escape($p->description),
            'fields'      => $p->fields,
        ], $pages);
    }

    // ------------------------------------------------------------ collections (SPEC 4.1)

    /**
     * Entries of a collection, for lists and archives. Without a collection, on an archive page (one with "list") or a
     * term page: the entries of the current page of that list, so pagination() fits. Filters run at build time:
     * term "taxonomy:term", where (field => value, or a list of values), sort ("-date", "title", "order", a field).
     * Title, url and description are escaped; url is '' for collections without pages. fields is raw (escape it
     * with $v->e()), terms is taxonomy => list of {id, name, url} (escaped). Only live entries; $unlisted adds the
     * unlisted ones (reachable by their address, kept out of lists unless a template asks). Hidden ones never come.
     *
     * @param array<string, mixed> $where
     * @return list<array{id: string, collection: string, title: string, url: string, description: string, fields: array<string, mixed>, terms: array<string, list<array>>}>
     */
    public function entries(string $collection = '', int $limit = 0, string $term = '', string $sort = '', array $where = [], int $offset = 0, bool $unlisted = false): array
    {
        if ($collection === '' && $term === '' && $where === [] && !$unlisted && ($spec = $this->site->listSpec($this->page)) !== null) {
            $list = $this->site->listed($this->page);
            if ($spec['per_page'] > 0) {
                $list = array_slice($list, ($this->page->pageNo - 1) * $spec['per_page'], $spec['per_page']);
            }
        } else {
            $list = $this->site->collections()->query($collection, $this->page->lang, $term, $where, $sort, $unlisted);
        }
        $list = array_slice($list, max(0, $offset), $limit > 0 ? $limit : null);
        return array_map(fn (Entry $e) => $this->entryArray($e), $list);
    }

    /**
     * Links for a paged list (archive and term pages): current page, total, prev/next URLs ('' at the ends) and every
     * page as {n, url, current}. URLs are escaped. With one page, total is 1 and pages is empty.
     * @return array{current: int, total: int, prev: string, next: string, pages: list<array{n: int, url: string, current: bool}>}
     */
    public function pagination(): array
    {
        $total = $this->site->pageCount($this->page);
        $cur = $this->page->pageNo;
        $base = $this->page->baseId();
        $url = fn (int $n): string => Html::escape($this->site->url($n === 1 ? $base : "$base~$n", $this->page->lang));
        $pages = [];
        for ($n = 1; $total > 1 && $n <= $total; $n++) {
            $pages[] = ['n' => $n, 'url' => $url($n), 'current' => $n === $cur];
        }
        return ['current' => $cur, 'total' => $total, 'prev' => $cur > 1 ? $url($cur - 1) : '', 'next' => $cur < $total ? $url($cur + 1) : '',
            'pages' => $pages];
    }

    /**
     * Terms of the current entry in a taxonomy, as {id, name, url, description, count, parent, fields} (name, url and
     * description escaped; url is '' without a term page). With $all, every term of the taxonomy in this language
     * (for a category list), with count = entries that have it.
     * @return list<array{id: string, name: string, url: string, description: string, count: int, parent: ?string, fields: array<string, mixed>}>
     */
    public function terms(string $taxonomy, bool $all = false): array
    {
        $c = $this->site->collections();
        if ($c->taxonomy($taxonomy) === null) {
            throw new LouException("\$v->terms('$taxonomy'): there is no taxonomies/$taxonomy.json");
        }
        $terms = $c->terms($taxonomy, $this->page->lang);
        $ids = $all ? array_keys($terms) : (array) (($this->page->data['terms'] ?? [])[$taxonomy] ?? []);
        $out = [];
        foreach ($ids as $id) {
            if (isset($terms[$id])) {
                $out[] = $this->termArray($terms[$id]);
            }
        }
        return $out;
    }

    /** The term of a term page ({id, taxonomy, name, description, url, fields}), null elsewhere. */
    public function term(): ?array
    {
        if ($this->page->kind !== Page::KIND_TERM) {
            return null;
        }
        [$tax, $id] = explode(':', $this->page->baseId(), 2);
        $t = $this->site->collections()->term($tax, $id, $this->page->lang);
        return $t === null ? null : ['taxonomy' => $tax] + $this->termArray($t);
    }

    /** The entry an entry field links to (e.g. 'author'), in this language; null when empty or not translated. */
    public function entry(string $path): ?array
    {
        return $this->related($path)[0] ?? null;
    }

    /** The entries an entry field (with "multiple": true) links to, in the field's order. @return list<array> */
    public function related(string $path): array
    {
        $def = $this->fieldDef($path);
        if ($def === null || $def['type'] !== 'entry') {
            throw new LouException("\$v->related('$path'): not an entry field of this collection");
        }
        $out = [];
        foreach ((array) $this->field($path, []) as $id) {
            $e = $this->site->collections()->entry($def['collection'], (string) $id, $this->page->lang);
            if ($e !== null && $this->site->collections()->visibility($e) !== Visibility::HIDDEN) {
                $out[] = $this->entryArray($e);
            }
        }
        return $out;
    }

    /** The previous entry of the current entry's collection, in the collection's order (null for the first). */
    public function prev(): ?array
    {
        return $this->neighbour(-1);
    }

    /** The next entry of the current entry's collection, in the collection's order (null for the last). */
    public function next(): ?array
    {
        return $this->neighbour(1);
    }

    private const MONTHS = [
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        'hu' => ['január', 'február', 'március', 'április', 'május', 'június', 'július', 'augusztus', 'szeptember', 'október', 'november', 'december'],
        'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
    ];
    private const DATE_FORMATS = [
        'en' => ['long' => '{month} {d}, {Y}', 'short' => '{Y}-{m}-{dd}'],
        'hu' => ['long' => '{Y}. {month} {d}.', 'short' => '{Y}. {m}. {dd}.'],
        'de' => ['long' => '{d}. {month} {Y}', 'short' => '{dd}.{m}.{Y}'],
    ];

    /**
     * A date field (2026-12-31, or a date and time) in the page's language, escaped. Formats: long ("December 31, 2026"),
     * short, iso; the site's strings can override date.long, date.short and date.months (12 names, comma-separated).
     * Empty when the field is empty or not a date. No intl extension needed.
     */
    public function date(string $path, string $format = 'long'): string
    {
        $v = $this->field($path);
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)/', $v, $m) || !Fields::validDate($m[0])) {
            return '';
        }
        if ($format === 'iso') {
            return Html::escape($m[0]);
        }
        $lang = $this->page->lang;
        $pattern = $this->site->string($lang, "date.$format") ?? (self::DATE_FORMATS[$lang] ?? self::DATE_FORMATS['en'])[$format]
            ?? throw new LouException("\$v->date(): unknown format '$format' (long, short or iso)");
        $months = ($s = $this->site->string($lang, 'date.months')) !== null ? array_map('trim', explode(',', $s)) : (self::MONTHS[$lang] ?? self::MONTHS['en']);
        return Html::escape(strtr($pattern, ['{Y}' => $m[1], '{m}' => $m[2], '{dd}' => $m[3], '{d}' => (string) (int) $m[3],
            '{month}' => $months[(int) $m[2] - 1] ?? $m[2]]));
    }

    private function neighbour(int $step): ?array
    {
        if ($this->page->kind !== Page::KIND_ENTRY) {
            return null;
        }
        [$col, $id] = explode('/', $this->page->id, 2);
        $list = $this->site->collections()->query($col, $this->page->lang); // the listed ones, in the collection's order
        foreach ($list as $i => $e) {
            if ($e->id === $id) {
                return isset($list[$i + $step]) ? $this->entryArray($list[$i + $step]) : null;
            }
        }
        return null;
    }

    /** The schema of a field of the current entry (top level), or null. */
    private function fieldDef(string $path): ?array
    {
        if ($this->page->kind !== Page::KIND_ENTRY) {
            return null;
        }
        $col = $this->site->collections()->collection(explode('/', $this->page->id, 2)[0]);
        return $col?->fields->defs[explode('.', $path)[0]] ?? null;
    }

    private function entryArray(Entry $e): array
    {
        $page = $this->site->entryPage($e);
        $terms = [];
        foreach ($e->terms as $tax => $ids) {
            foreach ($ids as $id) {
                if (($t = $this->site->collections()->term($tax, $id, $e->lang)) !== null) {
                    $terms[$tax][] = $this->termArray($t, false);
                }
            }
        }
        return [
            'id'          => $e->id,
            'collection'  => $e->collection,
            'title'       => Html::escape($e->title),
            'url'         => $page !== null ? Html::escape($this->site->url($page->id, $e->lang)) : '',
            'description' => Html::escape($e->description),
            'fields'      => $e->fields,
            'terms'       => $terms,
        ];
    }

    private function termArray(Term $t, bool $count = true): array
    {
        $page = $this->site->termPage($t);
        return [
            'id'          => $t->id,
            'name'        => Html::escape($t->name),
            'url'         => $page !== null ? Html::escape($this->site->url($page->id, $t->lang)) : '',
            'description' => Html::escape($t->description),
            'count'       => $count ? count($this->site->collections()->withTerm($t->taxonomy, $t->id, $t->lang)) : 0,
            'parent'      => $t->parent,
            'fields'      => $t->fields,
        ];
    }

    /**
     * This page in every language it exists in (for the language switcher and hreflang).
     *
     * @return list<array{lang: string, url: string, absolute: string, current: bool}>
     */
    public function alternates(): array
    {
        $base = rtrim((string) $this->site->app->config['base_url'], '/');
        $out = [];
        foreach ($this->site->languages() as $lang) {
            $p = $this->site->page($this->page->id, $lang);
            if ($p === null || ($p->isHidden() && $lang !== $this->page->lang)) {
                continue; // (a hidden page shows itself in previews, but no switcher links to it)
            }
            $out[] = [
                'lang'     => $lang,
                'url'      => Html::escape($this->site->url($this->page->id, $lang)),
                'absolute' => Html::escape($base . $this->site->path($this->page->id, $lang)),
                'current'  => $lang === $this->page->lang,
            ];
        }
        return $out;
    }

    /**
     * The <head> tags after the title and description: the robots rule for hidden pages, and (with base_url)
     * the canonical link, hreflang alternates, Open Graph/Twitter tags and JSON-LD. $v->head() includes it.
     */
    public function seoLinks(): string
    {
        $seo = $this->seo();
        $noindex = $seo->noindex($this->page);
        $out = $noindex ? "<meta name=\"robots\" content=\"noindex\">\n" : '';
        $base = rtrim((string) $this->site->app->config['base_url'], '/');
        if ($base === '' || $this->page->isSpecial()) {
            return $out;
        }
        $canonical = $this->absoluteUrl($this->page->id);
        $out .= '<link rel="canonical" href="' . $canonical . '">' . "\n";
        // hidden pages don't take part in hreflang, and are never named as another page's alternate
        $alts = $noindex ? [] : array_values(array_filter($this->alternates(),
            fn (array $a) => !$seo->noindex($this->site->page($this->page->id, $a['lang']))));
        if (count($alts) > 1) {
            foreach ($alts as $a) {
                $out .= '<link rel="alternate" hreflang="' . $a['lang'] . '" href="' . $a['absolute'] . '">' . "\n";
            }
            $def = $this->site->defaultLanguage();
            if (in_array($def, array_column($alts, 'lang'), true)) {
                $out .= '<link rel="alternate" hreflang="x-default" href="' . $this->absoluteUrl($this->page->id, $def) . '">' . "\n";
            }
        }
        if ($this->page->pageNo === 1) {
            foreach (Feeds::forPage($this->site, $this->page) as $col) {
                if (($feed = Feeds::path($this->site, $col, $this->page->lang)) !== null) {
                    $list = $this->site->page((string) $col->base, $this->page->lang);
                    $out .= '<link rel="alternate" type="application/atom+xml" title="' . Html::escape($list->title ?? $col->id)
                        . '" href="' . Html::escape($base . $feed) . '">' . "\n";
                }
            }
        }
        if ($seo->enabled('social_tags')) {
            $out .= $this->socialTags($base, $canonical);
        }
        if ($seo->enabled('structured_data') && ($doc = $seo->jsonLd($this->page)) !== null) {
            // a data block, not a script: browsers don't run it, so the CSP doesn't apply
            $out .= '<script type="application/ld+json">' . Seo::encodeJsonLd($doc) . "</script>\n";
        }
        return $out;
    }

    /** Open Graph and Twitter card tags (seo.social_tags, on by default). */
    private function socialTags(string $base, string $canonical): string
    {
        $seo = $this->seo();
        $meta = static fn (string $attr, string $name, string $value): string
            => '<meta ' . $attr . '="' . $name . '" content="' . Html::escape($value) . "\">\n";
        $out = $meta('property', 'og:type', $seo->articleCollection($this->page) !== null ? 'article' : 'website')
            . $meta('property', 'og:site_name', $seo->siteName($this->page->lang))
            . $meta('property', 'og:title', $seo->shareTitle($this->page));
        if (trim($this->page->description) !== '') {
            $out .= $meta('property', 'og:description', $this->page->description);
        }
        $out .= '<meta property="og:url" content="' . $canonical . "\">\n";
        $img = $seo->shareImage($this->page);
        if ($img !== null) {
            $out .= $meta('property', 'og:image', Seo::absolute($base, $img['src']));
            if ($img['width'] > 0 && $img['height'] > 0) {
                $out .= $meta('property', 'og:image:width', (string) $img['width']) . $meta('property', 'og:image:height', (string) $img['height']);
            }
            if ($img['alt'] !== '') {
                $out .= $meta('property', 'og:image:alt', $img['alt']);
            }
        }
        return $out . $meta('name', 'twitter:card', $img !== null ? 'summary_large_image' : 'summary');
    }
}
