<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\Content\Fields;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Str;

/**
 * Stores an uploaded video or download (fields of type "video" and "file") in site/assets/uploads/YYYY/, as uploaded:
 * videos are not converted, documents not changed. Only the file types on the allow-lists pass, and the content has
 * to look like the type its name claims (checked with finfo), so a script renamed to .pdf is refused. Markup, SVG and
 * code are never accepted: they could run scripts on the site's own address.
 */
final class FileUpload
{
    /** extension => MIME types finfo may report for it */
    public const VIDEO = [
        'mp4'  => ['video/mp4', 'application/mp4', 'video/x-m4v'],
        'webm' => ['video/webm', 'audio/webm'],
        'ogv'  => ['video/ogg', 'application/ogg'],
        'mov'  => ['video/quicktime', 'video/mp4'],
    ];
    public const FILES = [
        'pdf'  => ['application/pdf'],
        'doc'  => ['application/msword', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xls'  => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'ppt'  => ['application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'odt'  => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods'  => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'odp'  => ['application/vnd.oasis.opendocument.presentation', 'application/zip'],
        'rtf'  => ['text/rtf', 'application/rtf'],
        'txt'  => ['text/plain'],
        'csv'  => ['text/csv', 'text/plain', 'application/csv'],
        'zip'  => ['application/zip', 'application/x-zip-compressed'],
        'mp3'  => ['audio/mpeg', 'audio/mp3', 'application/octet-stream'],
        'm4a'  => ['audio/mp4', 'audio/x-m4a', 'video/mp4'],
        'ogg'  => ['audio/ogg', 'application/ogg', 'video/ogg'],
        'wav'  => ['audio/wav', 'audio/x-wav', 'audio/wave'],
        'epub' => ['application/epub+zip', 'application/zip'],
    ];
    public const KINDS = ['video', 'file'];
    private const DEFAULT_MAX = ['video' => 200 * 1024 * 1024, 'file' => 50 * 1024 * 1024];

    /** @param int $maxBytes 0 = the default for the kind (video 200 MB, file 50 MB) */
    public function __construct(private readonly int $maxBytes = 0)
    {
    }

    /**
     * @param string      $kind        'video' or 'file'
     * @param list<string>|null $accept file types a field allows (its "accept"), within the kind's allow-list
     * @param string|null $replacePath an existing upload (/assets/uploads/…) to overwrite, with the same file type
     * @return array{src: string, size: int, type: string}
     */
    public function process(string $tmpFile, string $origName, string $siteDir, string $kind = 'file', ?string $replacePath = null, ?array $accept = null): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new LouException("Unknown upload kind '$kind'");
        }
        if (!is_file($tmpFile) || filesize($tmpFile) === 0) {
            throw new LouException('Upload failed');
        }
        $max = $this->maxBytes > 0 ? $this->maxBytes : self::DEFAULT_MAX[$kind];
        $size = (int) filesize($tmpFile);
        if ($size > $max) {
            throw new LouException('The file is too large (max ' . round($max / 1048576) . ' MB)');
        }
        $allowed = $kind === 'video' ? self::VIDEO : self::FILES;
        if ($accept !== null) {
            $allowed = array_intersect_key($allowed, array_flip($accept));
        }
        $ext = strtolower(pathinfo($replacePath ?? $origName, PATHINFO_EXTENSION));
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        if ($replacePath !== null && strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== $ext) {
            throw new LouException("A replacement has to be the same type of file (.$ext)");
        }
        if (!isset($allowed[$ext])) {
            throw new LouException('This type of file is not allowed here. Allowed: ' . implode(', ', array_keys($allowed)));
        }
        $mime = self::sniff($tmpFile);
        if ($mime !== null && !in_array($mime, $allowed[$ext], true)) {
            throw new LouException("The file doesn't look like a .$ext file");
        }
        if ($replacePath !== null) {
            if (!self::replaceable($replacePath)) {
                throw new LouException('Only uploaded files (under /assets/uploads/) can be replaced');
            }
            $rel = ltrim($replacePath, '/');
        } else {
            $rel = 'assets/uploads/' . gmdate('Y') . '/' . Str::slug(pathinfo($origName, PATHINFO_FILENAME), $kind)
                . '-' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $ext;
        }
        $dest = rtrim($siteDir, '/') . '/' . $rel;
        Fs::ensureDir(dirname($dest));
        // next to $dest first, then swapped in: a replaced file may be a hard link shared with a preview or a build
        $tmp = dirname($dest) . '/.' . basename($dest) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!(PHP_SAPI === 'cli' ? copy($tmpFile, $tmp) : move_uploaded_file($tmpFile, $tmp))) {
            @unlink($tmp);
            throw new LouException('Saving the file failed');
        }
        try {
            Fs::moveInto($tmp, $dest);
        } catch (LouException) {
            @unlink($tmp);
            throw new LouException('Saving the file failed');
        }
        return ['src' => '/' . $rel, 'size' => $size, 'type' => $ext];
    }

    /** Whether a path is an editor upload that may be overwritten: /assets/uploads/…, no tricks. */
    public static function replaceable(string $path): bool
    {
        return (bool) preg_match('#^/assets/uploads/[A-Za-z0-9._/-]+\.[A-Za-z0-9]+$#', $path) && !str_contains($path, '..')
            && !str_contains($path, '//');
    }

    /** The MIME type finfo sees, or null when the fileinfo extension is missing. */
    private static function sniff(string $file): ?string
    {
        if (!function_exists('finfo_open')) {
            return null;
        }
        $f = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $f ? finfo_file($f, $file) : false;
        return is_string($mime) ? $mime : null;
    }

    /** @return list<string> the file types of a kind (as Fields lists them) */
    public static function types(string $kind): array
    {
        return $kind === 'video' ? Fields::VIDEO_TYPES : Fields::FILE_TYPES;
    }
}
