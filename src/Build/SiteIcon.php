<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\App;
use Lou\Support\Fs;
use Lou\Support\Html;

/**
 * The site's own tab icon, shown on the admin's tabs too. Live builds read the icon links of the home page in the
 * default language (templates or custom head code: <link rel="icon">, "shortcut icon", or "apple-touch-icon" as a
 * last resort) and copy the file they point to into the endpoint folder as site-icon.<ext>. The admin links that
 * copy, so it loads on a separate admin address too (which serves only the endpoint folder) and stays within the
 * admin's img-src 'self'. Nothing about the admin reaches the site: the copy sits next to Lou's own icon.svg and
 * holds what every visitor already gets. Without an icon link, or one Lou can't use (another site, data:, a missing
 * file, an unknown type, over 1 MB), the admin keeps Lou's icon.
 */
final class SiteIcon
{
    public const NAME = 'site-icon';
    public const MAX_BYTES = 1024 * 1024;
    public const TYPES = [
        'svg'  => 'image/svg+xml',
        'png'  => 'image/png',
        'ico'  => 'image/x-icon',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
    ];

    /**
     * The icon addresses a page links, best first: rel="icon" (SVG before the rest, else in page order), then
     * apple-touch-icon.
     * @return list<string>
     */
    public static function links(string $html): array
    {
        $icons = $touch = [];
        if (!preg_match_all('/<link\b[^>]*>/i', $html, $tags)) {
            return [];
        }
        foreach ($tags[0] as $tag) {
            if (!preg_match('/\srel\s*=\s*(["\']?)([^"\'>]*)\1/i', $tag, $rel) || !preg_match('/\shref\s*=\s*(["\'])(.*?)\1/is', $tag, $href)) {
                continue;
            }
            $rels = preg_split('/\s+/', strtolower(trim($rel[2]))) ?: [];
            $url = html_entity_decode(trim($href[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (in_array('icon', $rels, true)) {
                $svg = preg_match('/\stype\s*=\s*["\']?image\/svg\+xml/i', $tag) || self::extension($url) === 'svg';
                $svg ? array_unshift($icons, $url) : $icons[] = $url;
            } elseif (in_array('apple-touch-icon', $rels, true) || in_array('apple-touch-icon-precomposed', $rels, true)) {
                $touch[] = $url;
            }
        }
        return [...$icons, ...$touch];
    }

    /**
     * Copy the first usable icon of $html from the build in $dir to <endpoint folder>/site-icon.<ext>.
     * Returns the copy's address, or null when there is none.
     */
    public static function write(App $app, string $html, string $dir): ?string
    {
        $base = rtrim((string) $app->config['base_url'], '/');
        foreach (self::links($html) as $url) {
            $file = self::localFile($url, $dir, $base);
            if ($file === null) {
                continue;
            }
            $content = (string) file_get_contents($file);
            if (self::extension($file) === 'svg' && !Html::svgIsSafe($content)) {
                continue; // the copy is served on the admin's address: an icon that could run a script stays out
            }
            $name = self::NAME . '.' . self::extension($file);
            Fs::write($dir . $app->endpoint($name), $content);
            return $app->endpoint($name);
        }
        return null;
    }

    /** The admin's tab icon: the live site's copy when there is one, otherwise Lou's own icon. @return array{href: string, type: string} */
    public static function forAdmin(App $app): array
    {
        $folder = $app->outputDir() . $app->endpoint();
        foreach (self::TYPES as $ext => $type) {
            if (is_file($folder . '/' . self::NAME . '.' . $ext)) {
                return ['href' => $app->endpoint(self::NAME . '.' . $ext), 'type' => $type];
            }
        }
        return ['href' => $app->endpoint('icon.svg'), 'type' => 'image/svg+xml'];
    }

    /** The built file an icon address points to, or null when it is elsewhere, missing, of an unknown type or too large. */
    private static function localFile(string $url, string $dir, string $base): ?string
    {
        if ($base !== '' && stripos($url, $base . '/') === 0) {
            $url = substr($url, strlen($base));
        }
        $path = rawurldecode((string) preg_replace('/[?#].*$/s', '', $url));
        // only a path on this site: not another site, not protocol-relative, not data:
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, "\0") || !isset(self::TYPES[self::extension($path)])) {
            return null;
        }
        $root = realpath($dir);
        $file = realpath($dir . $path);
        if ($root === false || $file === false || !str_starts_with($file, $root . '/') || !is_file($file)) {
            return null;
        }
        $size = filesize($file);
        return $size === false || $size === 0 || $size > self::MAX_BYTES ? null : $file;
    }

    private static function extension(string $url): string
    {
        return strtolower(pathinfo((string) preg_replace('/[?#].*$/s', '', $url), PATHINFO_EXTENSION));
    }
}
