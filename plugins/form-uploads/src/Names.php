<?php

declare(strict_types=1);

namespace Lou\Plugin\FormUploads;

use Lou\Support\Str;

/** The visitor's file name, used only to show and to name downloads. Files on disk get random names. */
final class Names
{
    public const MAX = 100;

    /**
     * Path parts, control characters, bidirectional overrides (U+202E turns "invoice\u{202E}fdp.exe" into what reads as
     * "invoiceexe.pdf") and zero-width characters go; the extension becomes the one Lou found.
     */
    public static function clean(string $clientName, string $ext): string
    {
        $name = str_replace('\\', '/', $clientName);
        $name = basename($name);
        if (!mb_check_encoding($name, 'UTF-8')) {
            $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        }
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $name));
        $dot = mb_strrpos($name, '.');
        if ($dot !== false && $dot > 0) {
            $name = mb_substr($name, 0, $dot);
        }
        $name = trim(mb_substr(trim($name, ' .'), 0, self::MAX), ' .');
        return ($name !== '' ? $name : 'file') . '.' . $ext;
    }

    /** Content-Disposition for a download: an ASCII name for old clients and the UTF-8 one (RFC 6266). */
    public static function disposition(string $name, bool $inline = false): string
    {
        $dot = strrpos($name, '.');
        $ext = $dot !== false ? strtolower((string) preg_replace('/[^a-z0-9]/i', '', substr($name, $dot + 1))) : '';
        $ascii = Str::slug($dot !== false ? substr($name, 0, $dot) : $name, 'file') . ($ext !== '' ? ".$ext" : '');
        return ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . "\"; filename*=UTF-8''" . rawurlencode($name);
    }

    /** "240 KB", "1.2 MB". */
    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
    }
}
