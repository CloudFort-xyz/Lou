<?php

declare(strict_types=1);

namespace Lou\Plugin\FormUploads;

/**
 * Decides whether an uploaded file is what it claims to be, and safe enough to keep. A file passes only when its
 * extension is allowed, its first bytes are that format's signature and finfo (where PHP has it) agrees.
 * Then, per format:
 * - images: GD must be able to read the header, at most 40 megapixels (FileField re-encodes them afterwards);
 * - PDF: %PDF- header and %%EOF trailer; refused when it is encrypted or names active content (JavaScript, launch
 *   actions, embedded files, rich media, XFA forms), also behind #xx name escapes and inside Flate-compressed streams;
 * - docx/xlsx/pptx and odt/ods/odp: read as zip without unpacking; entry count and unpacked size capped, no path
 *   tricks, the format's main part present, no macros (vbaProject.bin, macroEnabled types, ODF Basic/Scripts), no
 *   embedded OLE objects or ActiveX;
 * - txt: valid UTF-8 without NUL bytes.
 * None of this makes a document harmless to open in an unpatched reader; it removes the known ways to carry code.
 */
final class Inspector
{
    public const MAX_PIXELS = 40_000_000;
    public const ZIP_MAX_ENTRIES = 2000;
    public const ZIP_MAX_UNPACKED = 100 * 1024 * 1024;
    public const PDF_MAX_INFLATED = 20 * 1024 * 1024;
    private const PDF_MAX_STREAMS = 5000;

    /** extension => MIME types finfo may report for it */
    private const MIME = [
        'jpg'  => ['image/jpeg', 'image/pjpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
        'gif'  => ['image/gif'],
        'pdf'  => ['application/pdf', 'application/x-pdf'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/octet-stream'],
        'odt'  => ['application/vnd.oasis.opendocument.text', 'application/zip', 'application/octet-stream'],
        'ods'  => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip', 'application/octet-stream'],
        'odp'  => ['application/vnd.oasis.opendocument.presentation', 'application/zip', 'application/octet-stream'],
        'txt'  => ['text/plain'],
    ];
    /** The Content-Type downloads are sent with: Lou's own, never what the visitor's browser claimed. */
    public const CONTENT_TYPE = [
        'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation', 'txt' => 'text/plain; charset=utf-8',
    ];
    /** OOXML: the part every file of the type has. */
    private const OOXML_MAIN = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];
    private const ODF_MIME = ['odt' => 'application/vnd.oasis.opendocument.text', 'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation'];

    /**
     * @param list<string> $allowed extensions the field takes
     * @return string the file's extension (jpeg becomes jpg)
     * @throws Refused
     */
    public static function check(string $file, string $clientName, array $allowed): string
    {
        $ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        if (!in_array($ext, $allowed, true) || !isset(Rules::TYPES[$ext]) || in_array($ext, Rules::NEVER, true)) {
            throw new Refused('form.error.file_type', "extension .$ext not allowed");
        }
        $head = (string) @file_get_contents($file, false, null, 0, 1024);
        if ($head === '') {
            throw new Refused('form.error.file_failed', 'empty file');
        }
        $kind = Rules::TYPES[$ext];
        if (!self::signature($kind, $ext, $head)) {
            throw new Refused('form.error.file_type', "content is not a .$ext file");
        }
        $mime = self::sniff($file);
        if ($mime !== null && !in_array($mime, self::MIME[$ext], true)) {
            throw new Refused('form.error.file_type', "finfo says $mime, not .$ext");
        }
        match ($kind) {
            'image' => self::image($file),
            'pdf'   => self::pdf($file),
            'ooxml' => self::ooxml($file, $ext),
            'odf'   => self::odf($file, $ext),
            'text'  => self::text($file),
        };
        return $ext;
    }

    private static function signature(string $kind, string $ext, string $head): bool
    {
        return match ($kind) {
            'image' => match ($ext) {
                'jpg'  => str_starts_with($head, "\xFF\xD8\xFF"),
                'png'  => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
                'gif'  => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
                'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            },
            'pdf'   => str_contains($head, '%PDF-'),
            'ooxml', 'odf' => str_starts_with($head, "PK\x03\x04"),
            'text'  => true,
        };
    }

    private static function sniff(string $file): ?string
    {
        if (!function_exists('finfo_open')) {
            return null;
        }
        $f = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $f ? finfo_file($f, $file) : false;
        return is_string($mime) ? $mime : null;
    }

    private static function image(string $file): void
    {
        $info = @getimagesize($file);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new Refused('form.error.file_type', 'not a readable image');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS || $info[0] < 1 || $info[1] < 1) {
            throw new Refused('form.error.file_type', "image of {$info[0]}x{$info[1]} pixels");
        }
    }

    /** Active content a PDF names. Matched as whole names: /JS but not /JSON, /EmbeddedFile(s) but not /EmbeddedFont. */
    private const PDF_ACTIVE = '~/(JavaScript|JS|Launch|EmbeddedFiles?|RichMedia|XFA|ImportData)(?![A-Za-z0-9])~';

    private static function pdf(string $file): void
    {
        $raw = (string) file_get_contents($file);
        if (!str_contains(substr($raw, -4096), '%%EOF')) {
            throw new Refused('form.error.file_type', 'PDF without %%EOF trailer');
        }
        if (self::pdfActive($raw)) {
            throw new Refused('form.error.file_unsafe', 'PDF with active content or encryption');
        }
        // dictionaries packed into compressed object streams are invisible above: inflate Flate streams (capped) and look again
        $budget = self::PDF_MAX_INFLATED;
        $offset = 0;
        for ($n = 0; $n < self::PDF_MAX_STREAMS && $budget > 0; $n++) {
            if (!preg_match('/stream\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE, $offset)) {
                break;
            }
            $start = $m[0][1] + strlen($m[0][0]);
            $end = strpos($raw, 'endstream', $start);
            if ($end === false) {
                break;
            }
            $offset = $end + 9;
            $data = @gzuncompress(rtrim(substr($raw, $start, $end - $start), "\r\n"), $budget);
            if ($data === false) {
                continue;
            }
            $budget -= strlen($data);
            if (self::pdfActive($data)) {
                throw new Refused('form.error.file_unsafe', 'PDF with active content in a compressed stream');
            }
        }
    }

    /** Whether PDF bytes name active content or encryption, after decoding #xx escapes in names (/J#61vaScript). */
    private static function pdfActive(string $bytes): bool
    {
        $decoded = (string) preg_replace_callback('~/[^\s/\[\]<>(){}%]+~', static fn (array $m): string =>
            str_contains($m[0], '#') ? (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn (array $h): string => chr((int) hexdec($h[1])), $m[0]) : $m[0], $bytes);
        return (bool) preg_match(self::PDF_ACTIVE, $decoded) || (bool) preg_match('~/Encrypt(?![A-Za-z0-9])~', $decoded);
    }

    /** @return \ZipArchive opened, with the entry count, sizes and names checked */
    private static function zip(string $file): \ZipArchive
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new Refused('form.error.file_failed', 'PHP zip extension missing');
        }
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw new Refused('form.error.file_type', 'not a readable zip');
        }
        if ($zip->numFiles < 1 || $zip->numFiles > self::ZIP_MAX_ENTRIES) {
            throw new Refused('form.error.file_type', "zip with {$zip->numFiles} entries");
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            if ($st === false) {
                throw new Refused('form.error.file_type', 'unreadable zip entry');
            }
            $name = (string) $st['name'];
            if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")) {
                throw new Refused('form.error.file_unsafe', "zip entry name $name");
            }
            $total += (int) $st['size'];
            if ($total > self::ZIP_MAX_UNPACKED) {
                throw new Refused('form.error.file_unsafe', 'zip unpacks too large');
            }
        }
        return $zip;
    }

    private static function ooxml(string $file, string $ext): void
    {
        $zip = self::zip($file);
        try {
            $types = $zip->getFromName('[Content_Types].xml', 1024 * 1024);
            if (!is_string($types) || $zip->locateName(self::OOXML_MAIN[$ext]) === false) {
                throw new Refused('form.error.file_type', "not a .$ext document");
            }
            if (stripos($types, 'macroEnabled') !== false || stripos($types, 'vbaProject') !== false) {
                throw new Refused('form.error.file_unsafe', 'macro-enabled document');
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = strtolower((string) $zip->getNameIndex($i));
                if (str_ends_with($name, '.bin') || str_contains($name, '/activex/') || str_contains($name, 'vbaproject')) {
                    throw new Refused('form.error.file_unsafe', "document part $name (macro, OLE object or ActiveX)");
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function odf(string $file, string $ext): void
    {
        $zip = self::zip($file);
        try {
            if (trim((string) $zip->getFromName('mimetype', 200)) !== self::ODF_MIME[$ext]) {
                throw new Refused('form.error.file_type', "not a .$ext document");
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = strtolower((string) $zip->getNameIndex($i));
                if (str_starts_with($name, 'basic/') || str_starts_with($name, 'scripts/') || str_ends_with($name, '.bin') || str_starts_with($name, 'object ')) {
                    throw new Refused('form.error.file_unsafe', "document part $name (macro or embedded object)");
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function text(string $file): void
    {
        $s = (string) file_get_contents($file);
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            $s = substr($s, 3);
        }
        if (str_contains($s, "\0") || !mb_check_encoding($s, 'UTF-8')) {
            throw new Refused('form.error.file_type', 'not UTF-8 text');
        }
    }
}
