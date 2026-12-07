<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\Support\Fs;
use Lou\Support\Html;

/**
 * Site-wide CSS kept in site/custom.css (Admin → Theme → Custom CSS, or assistants over MCP). It is not part of
 * the theme: switching or uploading a theme leaves it alone. Builds copy it to /custom.css and every page links
 * it right before </head>, so it comes after the theme's own stylesheets and wins over them. It is a real file,
 * cached like the theme's CSS (with a content hash), allowed by the strict CSP, and shown in previews and the editor.
 */
final class CustomCss
{
    public const FILE = 'custom.css';
    public const URL = '/custom.css';
    public const MAX_BYTES = 256 * 1024;

    /** The CSS in a site folder, '' when there is none (or only whitespace). */
    public static function read(string $siteDir): string
    {
        $file = $siteDir . '/' . self::FILE;
        $css = is_file($file) ? (string) file_get_contents($file) : '';
        return trim($css) === '' ? '' : $css;
    }

    /** Normalise what was typed: Unix line endings, one final newline; '' for nothing but whitespace. */
    public static function clean(string $css): string
    {
        $css = rtrim(str_replace(["\r\n", "\r"], "\n", $css));
        return $css === '' ? '' : $css . "\n";
    }

    /**
     * Problems that stop the CSS from being saved (empty = OK). HTML and PHP tags are refused: the file is never
     * put inside a <style> element, but a tag in a stylesheet is always a paste of the wrong thing.
     * @return list<string>
     */
    public static function check(string $css): array
    {
        if (strlen($css) > self::MAX_BYTES) {
            return ['The custom CSS is too large (max 256 KB). Put large stylesheets into the theme instead.'];
        }
        if (!mb_check_encoding($css, 'UTF-8')) {
            return ['The custom CSS is not valid UTF-8 text.'];
        }
        if (preg_match('/<\/?(style|script|link|html|head|body)\b|<\?|<!--/i', $css)) {
            return ['Paste only CSS rules, without HTML tags such as <style> or <script>.'];
        }
        return [];
    }

    /**
     * Mistakes that browsers survive but that usually break the rules after them: braces that don't match,
     * comments or strings that are never closed. Also notes files loaded from other sites, which the strict
     * security policy blocks. Saved anyway; shown to the admin, to assistants and as build warnings.
     * @param ?\Closure $tr translates (text, vars) for the admin; English with the values filled in without it
     * @return list<string>
     */
    public static function warnings(string $css, ?\Closure $tr = null): array
    {
        $out = [];
        $depth = 0;
        $line = 1;
        $openedAt = [];
        $len = strlen($css);
        for ($i = 0; $i < $len; $i++) {
            $c = $css[$i];
            if ($c === "\n") {
                $line++;
            } elseif ($c === '/' && ($css[$i + 1] ?? '') === '*') {
                $end = strpos($css, '*/', $i + 2);
                if ($end === false) {
                    $out[] = self::say($tr, 'A comment that starts on line {line} is never closed with */.', ['line' => $line]);
                    $depth = 0;
                    $openedAt = [];
                    break;
                }
                $line += substr_count($css, "\n", $i, $end - $i);
                $i = $end + 1;
            } elseif ($c === '"' || $c === "'") {
                $start = $line;
                for ($i++; $i < $len && $css[$i] !== $c && $css[$i] !== "\n"; $i++) {
                    if ($css[$i] === '\\' && $i + 1 < $len) {
                        $line += (int) ($css[++$i] === "\n");
                    }
                }
                if ($i >= $len || $css[$i] === "\n") {
                    $out[] = self::say($tr, 'A text in quotes on line {line} is not closed on the same line.', ['line' => $start]);
                    $line += (int) ($i < $len);
                }
            } elseif ($c === '{') {
                $depth++;
                $openedAt[] = $line;
            } elseif ($c === '}') {
                if ($depth === 0) {
                    $out[] = self::say($tr, 'The } on line {line} has no { to close.', ['line' => $line]);
                } else {
                    $depth--;
                    array_pop($openedAt);
                }
            }
        }
        if ($depth > 0) {
            $out[] = $depth === 1 ? self::say($tr, 'The { on line {line} is never closed with }.', ['line' => $openedAt[0]])
                : self::say($tr, '{n} { are never closed with } (the first on line {line}).', ['n' => $depth, 'line' => $openedAt[0]]);
        }
        if (preg_match_all('/(?:@import\s+|url\(\s*)["\']?\s*((?:https?:)?\/\/[^\s"\')]+)/i', $css, $m)) {
            $hosts = array_values(array_unique(array_map(static fn (string $u): string => (string) parse_url(str_starts_with($u, '//') ? "https:$u" : $u, PHP_URL_HOST), $m[1])));
            $out[] = self::say($tr, 'Files from other sites ({hosts}) are blocked by the site\'s strict security policy. Upload fonts and images to the site instead.',
                ['hosts' => implode(', ', array_filter($hosts))]);
        }
        return $out;
    }

    /** @param array<string, string|int> $vars */
    private static function say(?\Closure $tr, string $text, array $vars): string
    {
        if ($tr !== null) {
            return $tr($text, $vars);
        }
        return strtr($text, array_combine(array_map(static fn (string $k): string => '{' . $k . '}', array_keys($vars)), array_map('strval', $vars)));
    }

    /** The <link> for the custom CSS, or '' when there is none. $prefix: a preview's URL prefix. */
    public static function linkTag(string $siteDir, string $prefix = ''): string
    {
        $css = self::read($siteDir);
        if ($css === '') {
            return '';
        }
        return '<link rel="stylesheet" href="' . Html::escape($prefix . self::URL . '?v=' . substr(md5($css), 0, 8)) . '">';
    }

    /** Put the link right before </head>, after the theme's stylesheets. Pages without a </head> are left as they are. */
    public static function inject(string $html, string $siteDir, string $prefix = ''): string
    {
        $tag = self::linkTag($siteDir, $prefix);
        if ($tag === '' || ($at = stripos($html, '</head>')) === false) {
            return $html;
        }
        return substr_replace($html, $tag . "\n", $at, 0);
    }

    /** Copy the CSS into a build. */
    public static function write(string $siteDir, string $outDir): void
    {
        $css = self::read($siteDir);
        if ($css !== '') {
            Fs::write($outDir . self::URL, $css);
        }
    }
}
