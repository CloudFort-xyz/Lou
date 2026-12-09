<?php

declare(strict_types=1);

namespace Lou\Bridge;

use Lou\Build\CustomCode;
use Lou\Build\CustomCss;
use Lou\LouException;
use Lou\Support\Html;

/** Which files under site/ the LLM bridge may read and write. */
final class PathPolicy
{
    private const TEXT_EXT = ['php', 'json', 'css', 'js', 'svg', 'txt', 'md', 'html'];
    private const BINARY_EXT = ['webp', 'jpg', 'jpeg', 'png', 'gif', 'ico', 'woff2', 'woff', 'ttf', 'otf'];
    public const MAX_TEXT = 512 * 1024;

    /** Font files assistants may upload as they are (upload_site_font), with the bytes each format starts with. */
    public const FONT_MAGIC = ['woff2' => ['wOF2'], 'woff' => ['wOFF'], 'ttf' => ["\x00\x01\x00\x00", 'true'], 'otf' => ['OTTO']];
    public const MAX_FONT = 2 * 1024 * 1024;

    /** Normalise and validate a path relative to site/. */
    public static function normalise(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if (str_starts_with($path, 'site/')) {
            $path = substr($path, 5);
        }
        if ($path === '' || str_contains($path, "\0") || preg_match('#(^|/)\.\.?(/|$)#', $path) || preg_match('#(^|/)\.#', $path)) {
            throw new LouException("Invalid path '$path' (relative to site/, no dotfiles or '..')");
        }
        if (!preg_match('#^[A-Za-z0-9_\-./]+$#', $path)) {
            throw new LouException("Invalid characters in path '$path' (use ASCII letters, digits, - _ . /)");
        }
        return $path;
    }

    public static function checkWrite(string $path): void
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'php' && !str_starts_with($path, 'templates/') && $path !== 'config.php') {
            throw new LouException('PHP files may only live in templates/ (or be site/config.php)');
        }
        if (!in_array($ext, self::TEXT_EXT, true)) {
            throw new LouException("Text files must be one of: " . implode(', ', self::TEXT_EXT) . ' (use upload_site_image for images)');
        }
        $top = explode('/', $path)[0];
        if (!in_array($top, ['templates', 'content', 'assets', 'collections', 'taxonomies', 'fields', 'page-types', 'config.php', 'menu.json', 'redirects.json', CustomCode::FILE, CustomCss::FILE], true)) {
            throw new LouException("Files must be under templates/, content/, assets/, collections/, taxonomies/, fields/ or page-types/, or be config.php, menu.json, redirects.json, code.json, custom.css");
        }
    }

    /**
     * Rules for a font written as it is (upload_site_font): a .woff2/.woff/.ttf/.otf file somewhere under assets/
     * (not assets/uploads/, which holds generated names), at most 2 MB, whose bytes really are that font format.
     */
    public static function checkFont(string $path, string $bytes): void
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!isset(self::FONT_MAGIC[$ext])) {
            throw new LouException('Fonts must be one of: ' . implode(', ', array_keys(self::FONT_MAGIC)) . " (got '$path')");
        }
        if (!str_starts_with($path, 'assets/') || str_starts_with($path, 'assets/uploads/') || self::isExecutableName($path)) {
            throw new LouException("Fonts go under assets/ (not assets/uploads/), e.g. assets/fonts/inter.woff2 (got '$path')");
        }
        if ($bytes === '' || strlen($bytes) > self::MAX_FONT) {
            throw new LouException("$path must be between 1 byte and 2 MB (got " . strlen($bytes) . ' bytes)');
        }
        $magic = array_filter(self::FONT_MAGIC[$ext], fn (string $m) => str_starts_with($bytes, $m));
        if ($magic === []) {
            throw new LouException("$path is not a .$ext font (its first bytes don't match the format)");
        }
    }

    /**
     * Files assistants may read but never write or delete. Custom code runs for every visitor and widens the CSP,
     * and only admins may change it in the admin; assistants can be connected (and their work published) by editors.
     */
    public const ASSISTANT_READ_ONLY = [CustomCode::FILE];

    /** Extra rule for the bridge on top of checkWrite(): refuses the files in ASSISTANT_READ_ONLY. */
    public static function checkAssistantWrite(string $path): void
    {
        if (in_array($path, self::ASSISTANT_READ_ONLY, true)) {
            throw new LouException("$path (custom code) is read-only for assistants. An administrator can change it in the admin under Settings → Custom code.");
        }
    }

    /**
     * Whether a server may run or interpret a file with this name: any dot-separated segment is a script extension
     * (case-insensitive, so shell.PHP and x.php.jpg count). Used for archives, where the other rules are a denylist.
     */
    public static function isExecutableName(string $path): bool
    {
        return (bool) preg_match('/\.(php\d?|phtml|phar|pht|phps|shtml?|cgi|pl|py|sh|asp|aspx|jsp)(\.|$)/i', basename($path));
    }

    /** Images, fonts and anything uploaded (videos, PDFs, documents…): never shown as text or diffed. */
    public static function isBinary(string $path): bool
    {
        return str_starts_with(ltrim($path, '/'), 'assets/uploads/') || in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::BINARY_EXT, true);
    }

    /** @return list<string> problems with the content (empty = OK) */
    public static function checkContent(string $path, string $content): array
    {
        if (strlen($content) > self::MAX_TEXT) {
            return ["$path is too large (max 512 KB)"];
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            return ["$path is not valid UTF-8"];
        }
        if ($path === CustomCss::FILE) {
            return CustomCss::check($content);
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'php'  => array_merge(
                TemplateGuard::check($content, $path),
                $path === 'config.php' && !preg_match('/^\s*<\?php\s.*return\s*\[/s', $content) ? ['config.php must return an array'] : [],
                // where the build writes, and how, belong to the server (installer, var/settings.json), not to a draft
                $path === 'config.php' && preg_match('/[\'"](output_dir|output_swap|keep_builds)[\'"]/', $content) ? ['config.php: output_dir, output_swap and keep_builds are server settings and can\'t be set here'] : [],
            ),
            'json' => $path === CustomCode::FILE ? CustomCode::check($content) : (json_decode($content) === null && trim($content) !== 'null' ? ["$path: invalid JSON (" . json_last_error_msg() . ')'] : []),
            'svg'  => Html::svgIsSafe($content) ? [] : ["$path: SVGs may not contain scripts, event handlers or entities"],
            'html' => preg_match('/<\?/', $content) ? ["$path: no PHP in .html files"] : [],
            default => [],
        };
    }
}
