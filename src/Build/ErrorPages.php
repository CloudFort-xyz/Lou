<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\App;
use Lou\Content\Page;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Http\Response;
use Lou\Support\Fs;
use Lou\Support\Html;
use Lou\View;

/**
 * The pages visitors see when something goes wrong: 403 (forbidden), 404 (not found), 500 (server error) and
 * 503 (unavailable), one set per language, written next to the site's pages on every live build.
 *
 * - 404 is the site's own not-found page (site/content/pages/not-found), so editors can change its text.
 * - 403, 500 and 503 use templates/error.php when the site has one, inside the site's layout, so they look like
 *   the rest of the site. The template gets the fields status, title, text and home (the link text).
 * - Without that template (or without a not-found page) Lou writes a plain, neutral page styled by error.css in
 *   the endpoint folder. It names neither Lou nor the web server.
 *
 * The wording comes from site/content/strings/<lang>.json (error.403.title, error.403.text, …, error.home), with
 * Lou's own English, Hungarian and German text as the fallback. The web root's .htaccess points ErrorDocument at these
 * files, and the PHP endpoints send the same files (response()) when they fail or hide something.
 */
final class ErrorPages
{
    /** Statuses with a page of their own besides 404. */
    public const STATUSES = [403, 500, 503];

    /** Lou's wording, used when the site's strings don't have it. Other languages get the English text. */
    public const DEFAULTS = [
        'en' => [
            403 => ['Access denied', 'You don’t have permission to open this page.'],
            404 => ['Page not found', 'The page may have moved, or it no longer exists.'],
            500 => ['Something went wrong', 'The server ran into a problem. Please try again in a few minutes.'],
            503 => ['Temporarily unavailable', 'The site is busy or being updated. Please try again in a few minutes.'],
            'home' => 'Go to the home page',
        ],
        'hu' => [
            403 => ['Hozzáférés megtagadva', 'Ehhez az oldalhoz nincs jogosultsága.'],
            404 => ['Az oldal nem található', 'Lehet, hogy az oldal elköltözött, vagy már nem létezik.'],
            500 => ['Hiba történt', 'A szerver hibába ütközött. Kérjük, próbálja újra néhány perc múlva.'],
            503 => ['Átmenetileg nem elérhető', 'Az oldal most túlterhelt, vagy éppen frissül. Kérjük, próbálja újra néhány perc múlva.'],
            'home' => 'Ugrás a kezdőlapra',
        ],
        'de' => [
            403 => ['Zugriff verweigert', 'Sie haben keine Berechtigung, diese Seite zu öffnen.'],
            404 => ['Seite nicht gefunden', 'Die Seite wurde möglicherweise verschoben oder existiert nicht mehr.'],
            500 => ['Etwas ist schiefgelaufen', 'Auf dem Server ist ein Problem aufgetreten. Bitte versuchen Sie es in ein paar Minuten erneut.'],
            503 => ['Vorübergehend nicht verfügbar', 'Die Website ist ausgelastet oder wird gerade aktualisiert. Bitte versuchen Sie es in ein paar Minuten erneut.'],
            'home' => 'Zur Startseite',
        ],
    ];

    public function __construct(private readonly Site $site)
    {
    }

    /**
     * Writes the error pages of every language into a build directory.
     * @param string $css web path of the stylesheet for the plain pages
     */
    public function write(string $dir, string $css): void
    {
        foreach ($this->site->languages() as $lang) {
            $prefix = $this->site->languagePrefix($lang);
            foreach (self::STATUSES as $status) {
                Fs::write("$dir$prefix/$status.html", $this->render($lang, $status, $css));
            }
            if ($this->site->page(Page::NOT_FOUND, $lang) === null) {
                Fs::write("$dir$prefix/404.html", $this->render($lang, 404, $css));
            }
        }
    }

    /** @return array{title: string, text: string, home: string} */
    public function strings(string $lang, int $status): array
    {
        $d = self::DEFAULTS[$lang] ?? self::DEFAULTS['en'];
        return [
            'title' => $this->site->string($lang, "error.$status.title") ?? $d[$status][0],
            'text'  => $this->site->string($lang, "error.$status.text") ?? $d[$status][1],
            'home'  => $this->site->string($lang, 'error.home') ?? $d['home'],
        ];
    }

    /** One error page: templates/error.php in the site's layout, or the plain page. */
    public function render(string $lang, int $status, string $css): string
    {
        $s = $this->strings($lang, $status);
        if ($status !== 404 && is_file($this->site->app->siteDir . '/templates/error.php')) {
            $fields = ['status' => $status] + $s;
            $page = new Page(Page::ERROR, $lang, '', $s['title'], '', '', 'error', null, $fields, ['title' => $s['title'], 'noindex' => true, 'fields' => $fields]);
            return (new View($this->site, $page))->render();
        }
        $home = $this->site->languagePrefix($lang) . '/';
        return self::plain($lang, $status, $s, $home, $this->siteName($lang), $css);
    }

    /** The plain page: no scripts or inline styles (the CSP forbids them), nothing that names the software. */
    public static function plain(string $lang, int $status, array $s, string $home, string $siteName, string $css): string
    {
        $e = static fn (string $v): string => Html::escape($v);
        return "<!doctype html>\n<html lang=\"{$e($lang)}\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n<meta name=\"robots\" content=\"noindex\">\n"
            . '<title>' . $e($s['title']) . ($siteName !== '' ? ' | ' . $e($siteName) : '') . "</title>\n"
            . "<link rel=\"stylesheet\" href=\"{$e($css)}\">\n</head>\n<body class=\"error-page\">\n<main>\n"
            . ($siteName !== '' ? "<p class=\"error-site\">{$e($siteName)}</p>\n" : '')
            . "<p class=\"error-code\">$status</p>\n<h1>{$e($s['title'])}</h1>\n<p>{$e($s['text'])}</p>\n"
            . "<p><a class=\"error-home\" href=\"{$e($home)}\">{$e($s['home'])}</a></p>\n</main>\n</body>\n</html>\n";
    }

    /**
     * ErrorDocument lines for one language folder ('' is the web root, which uses the default language).
     * 410 (a removed page with that redirect status) shows the not-found page too.
     */
    public static function htaccess(string $prefix): string
    {
        $out = '';
        foreach ([403 => 403, 404 => 404, 410 => 404, 500 => 500, 503 => 503] as $status => $page) {
            $out .= "ErrorDocument $status $prefix/$page.html\n";
        }
        return $out;
    }

    /** Web path of the stylesheet of the plain pages, with a hash of its content so browsers fetch a changed one. */
    public static function css(App $app): string
    {
        $file = $app->stubsDir . '/_lou/error.css';
        return $app->endpoint('error.css') . (is_file($file) ? '?v=' . substr(hash_file('sha256', $file), 0, 10) : '');
    }

    /**
     * For the PHP endpoints: the built page of a status in the default language, or the plain page when the site
     * was never built.
     */
    public static function response(App $app, int $status): Response
    {
        $lang = (string) $app->config['default_language'];
        $prefix = $app->config['prefix_default'] ? '/' . $lang : '';
        $file = $app->outputDir() . "$prefix/$status.html";
        $html = is_file($file) ? (string) file_get_contents($file) : '';
        if ($html === '') {
            $d = self::DEFAULTS[$lang] ?? self::DEFAULTS['en'];
            $html = self::plain($lang, $status, ['title' => $d[$status][0] ?? $d[500][0], 'text' => $d[$status][1] ?? $d[500][1], 'home' => $d['home']],
                $prefix . '/', (string) $app->config['name'], self::css($app));
        }
        return Response::html($status, $html);   // send() adds Cache-Control: no-store
    }

    private function siteName(string $lang): string
    {
        return (new Seo($this->site))->siteName($lang);
    }
}
