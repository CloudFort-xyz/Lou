<?php

declare(strict_types=1);

namespace Lou\Problems;

/**
 * Takes personal and secret details out of a text before it goes into the problem log (and so into a report).
 *
 * Paths become relative to the install folder, and other absolute paths lose their folders, so the log doesn't tell
 * where on the server Lou lives. Email addresses, IP addresses, tokens and keys (long runs of hex or base64, lou_…,
 * Bearer …) and query strings of addresses are replaced with a placeholder. What remains is Lou's own wording, file
 * names, line numbers and tool names: enough to find a bug, nothing about the people using the site.
 */
final class Redact
{
    /** The longest text kept; anything after it is cut off with "…". */
    public const MAX = 4000;

    public static function text(string $text, string $root = '', int $max = self::MAX): string
    {
        if ($root !== '') {
            foreach (array_unique(array_filter([rtrim($root, '/'), (string) realpath($root)])) as $r) {
                $text = str_replace($r . '/', '', $text);
            }
        }
        $text = (string) preg_replace([
            '#\b(https?://[^\s?\#\'"]+)\?[^\s\'"]*#i',                         // query strings (tokens, passwords, keys)
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',                        // email addresses
            '/\bBearer\s+[^\s"\']+/i',
            '/\blou_[A-Za-z0-9_-]{6,}/',                                       // Lou's bridge tokens and keys
            '/\b(password|passwd|pass|secret|token|key|api_key|apikey)(\s*[=:]\s*)[^\s,;&\'"]+/i',
            '/\b[a-f0-9]{32,}\b/i',                                            // hashes, hex keys
            '/\b(?=[A-Za-z0-9+_-]*\d)(?=[A-Za-z0-9+_-]*[A-Z])(?=[A-Za-z0-9+_-]*[a-z])[A-Za-z0-9+_-]{32,}={0,2}/', // keys: long, mixed case and digits
            '/\b(?:\d{1,3}\.){3}\d{1,3}\b/',                                   // IPv4
            '/\b(?:[a-f0-9]{1,4}:){3,7}[a-f0-9]{1,4}\b/i',                     // IPv6
            '#(?<![\w.])(?:/(?:home|var|srv|usr|opt|tmp|private|Users|www|data|mnt)(?:/[^\s/:\'"()]+)+/)#',
            '#\b[A-Z]:\\\\(?:[^\s\\\\:\'"]+\\\\)+#i',                          // Windows folders
        ], [
            '$1?…', '[email]', 'Bearer [token]', 'lou_[token]', '$1$2[secret]', '[secret]', '[secret]', '[ip]', '[ip]', '…/', '…\\',
        ], $text);
        if (mb_strlen($text) > $max) {
            $text = rtrim(mb_substr($text, 0, $max - 1)) . '…';
        }
        return $text;
    }

    /** A short single-line value (a tool name, a form id): no line breaks, no control characters, at most $max characters. */
    public static function line(string $text, int $max = 200): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
    }
}
