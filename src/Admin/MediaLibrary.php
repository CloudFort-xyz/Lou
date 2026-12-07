<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\LouException;
use Lou\Support\Fs;

/**
 * The admin's Media page: the files in site/assets/uploads/ (what editors uploaded) and, read-mostly, the
 * images of the theme (the rest of site/assets/). Folders are virtual: they only sort files on the Media
 * page and live in site/media.json, so moving a file never changes its address and nothing that links to
 * it breaks. Works on one site/ directory (a person's draft); changes reach the site through Review.
 *
 * media.json: {"folders": ["Logos", "Products", "Products/Bottles"], "files": {"/assets/uploads/2026/a.webp": {"folder": "Logos", "added": "2026-12-06T10:00:00+00:00"}}}
 */
final class MediaLibrary
{
    public const FILE = 'media.json';
    public const TYPES = ['image', 'video', 'audio', 'pdf', 'document', 'archive', 'other'];
    private const UPLOADS = 'assets/uploads/';
    private const IMAGE_EXT = ['webp', 'jpg', 'jpeg', 'png', 'gif', 'svg', 'avif', 'ico'];
    public const MAX_FOLDER_DEPTH = 3;

    private ?array $meta = null;

    /**
     * @param string      $siteDir the site/ directory to read and change (a draft's)
     * @param string|null $liveDir the live site/, for the dates of files uploaded before Media kept them
     */
    public function __construct(private readonly string $siteDir, private readonly ?string $liveDir = null)
    {
    }

    public static function typeOf(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match (true) {
            in_array($ext, self::IMAGE_EXT, true)                                         => 'image',
            in_array($ext, ['mp4', 'webm', 'ogv', 'mov'], true)                           => 'video',
            in_array($ext, ['mp3', 'm4a', 'ogg', 'wav'], true)                            => 'audio',
            $ext === 'pdf'                                                                => 'pdf',
            in_array($ext, ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv', 'epub'], true) => 'document',
            $ext === 'zip'                                                                => 'archive',
            default                                                                       => 'other',
        };
    }

    /** The MIME type to serve a file of the library with (only types the library knows; anything else is a download). */
    public static function mimeOf(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'webp' => 'image/webp', 'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'avif' => 'image/avif',
            'ico'  => 'image/x-icon', 'svg' => 'image/svg+xml',
            'mp4'  => 'video/mp4', 'webm' => 'video/webm', 'ogv' => 'video/ogg', 'mov' => 'video/quicktime',
            'mp3'  => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
            'pdf'  => 'application/pdf', 'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
            default => 'application/octet-stream',
        };
    }

    /** "820 KB", "1.4 MB": a file size for people. */
    public static function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 * 1024 => rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MB',
            $bytes >= 1024        => (string) max(1, (int) round($bytes / 1024)) . ' KB',
            default               => $bytes . ' B',
        };
    }

    /**
     * A file's address as content uses it ("/assets/uploads/2026/a.webp"), checked: a plain path under assets/
     * that exists. Throws otherwise.
     */
    public function src(string $src): string
    {
        $rel = ltrim(trim($src), '/');
        if (!preg_match('#^assets/[A-Za-z0-9_\-./]+$#', $rel) || str_contains($rel, '..') || preg_match('#(^|/)\.#', $rel)
            || !is_file($this->siteDir . '/' . $rel)) {
            throw new LouException('No such file');
        }
        return '/' . $rel;
    }

    public function path(string $src): string
    {
        return $this->siteDir . $this->src($src);
    }

    public static function isUpload(string $src): bool
    {
        return str_starts_with(ltrim($src, '/'), self::UPLOADS);
    }

    /**
     * Every file of the library: uploads, then the theme's images.
     *
     * @return list<array{src: string, name: string, ext: string, type: string, size: int, folder: string, theme: bool, added: string, width: ?int, height: ?int}>
     */
    public function items(): array
    {
        $out = [];
        foreach (Fs::files($this->siteDir . '/assets') as $rel) {
            $src = '/assets/' . $rel;
            $upload = self::isUpload($src);
            $type = self::typeOf($rel);
            if (str_contains($rel, '/.') || str_starts_with($rel, '.') || (!$upload && $type !== 'image')) {
                continue;
            }
            $out[] = $this->describe($src, $upload);
        }
        return $out;
    }

    /** One file of the library, or null. */
    public function item(string $src): ?array
    {
        try {
            $src = $this->src($src);
        } catch (LouException) {
            return null;
        }
        $upload = self::isUpload($src);
        return $upload || self::typeOf($src) === 'image' ? $this->describe($src, $upload) : null;
    }

    private function describe(string $src, bool $upload): array
    {
        $file = $this->siteDir . $src;
        $type = self::typeOf($src);
        $w = $h = null;
        if ($type === 'image' && !str_ends_with(strtolower($src), '.svg') && ($info = @getimagesize($file))) {
            [$w, $h] = $info;
        }
        $meta = $this->meta()['files'][$src] ?? [];
        $added = (string) ($meta['added'] ?? '');
        if ($added === '') {
            $live = $this->liveDir !== null && is_file($this->liveDir . $src) ? $this->liveDir . $src : $file;
            $added = gmdate('c', (int) filemtime($live));
        }
        return [
            'src'    => $src,
            'name'   => basename($src),
            'ext'    => strtolower(pathinfo($src, PATHINFO_EXTENSION)),
            'type'   => $type,
            'size'   => (int) filesize($file),
            'folder' => $upload ? $this->knownFolder((string) ($meta['folder'] ?? '')) : '',
            'theme'  => !$upload,
            'added'  => $added,
            'width'  => $w,
            'height' => $h,
        ];
    }

    /**
     * The files that match: $type one of TYPES (or '' for any, ':unused' for files nothing uses; needs withUsage()), $folder a folder ('' = all uploads,
     * ':theme' = the theme's images, ':none' = uploads in no folder), $q part of the name.
     * $sort: new (default), old, name, size.
     */
    public function filter(array $items, string $type = '', string $folder = '', string $q = '', string $sort = 'new'): array
    {
        $q = mb_strtolower(trim($q));
        $items = array_values(array_filter($items, function (array $i) use ($type, $folder, $q): bool {
            if ($type === ':unused' ? ($i['uses'] ?? 1) > 0 : $type !== '' && $i['type'] !== $type) {
                return false;
            }
            $ok = match ($folder) {
                ':theme' => $i['theme'],
                ':none'  => !$i['theme'] && $i['folder'] === '',
                ''       => !$i['theme'],
                default  => !$i['theme'] && ($i['folder'] === $folder || str_starts_with($i['folder'], $folder . '/')),
            };
            return $ok && ($q === '' || str_contains(mb_strtolower($i['name']), $q));
        }));
        usort($items, match ($sort) {
            'old'   => fn ($a, $b) => [$a['added'], $a['src']] <=> [$b['added'], $b['src']],
            'name'  => fn ($a, $b) => strnatcasecmp($a['name'], $b['name']),
            'size'  => fn ($a, $b) => $b['size'] <=> $a['size'],
            default => fn ($a, $b) => [$b['added'], $b['src']] <=> [$a['added'], $a['src']],
        });
        return $items;
    }

    /** How many files there are of each type (uploads and theme images), for the type tabs. @return array<string, int> */
    public static function counts(array $items): array
    {
        $out = array_fill_keys(self::TYPES, 0);
        foreach ($items as $i) {
            $out[$i['type']]++;
        }
        return $out;
    }

    // ---------------------------------------------------------------- folders (virtual)

    /** Every folder, parents before children, sorted by name. @return list<string> */
    public function folders(): array
    {
        $all = [];
        foreach ($this->meta()['folders'] as $f) {
            $parts = explode('/', $f);
            for ($i = 1; $i <= count($parts); $i++) {
                $all[implode('/', array_slice($parts, 0, $i))] = true;
            }
        }
        $all = array_keys($all);
        usort($all, fn ($a, $b) => strnatcasecmp(str_replace('/', "\0", $a), str_replace('/', "\0", $b)));
        return $all;
    }

    /** Files per folder, including their subfolders'. @return array<string, int> */
    public function folderCounts(array $items): array
    {
        $out = array_fill_keys($this->folders(), 0);
        foreach ($items as $i) {
            if ($i['theme'] || $i['folder'] === '') {
                continue;
            }
            $parts = explode('/', $i['folder']);
            for ($n = 1; $n <= count($parts); $n++) {
                $key = implode('/', array_slice($parts, 0, $n));
                $out[$key] = ($out[$key] ?? 0) + 1;
            }
        }
        return $out;
    }

    /** Add a folder ($parent '' = top level). Returns its path. */
    public function addFolder(string $name, string $parent = ''): string
    {
        $name = self::folderName($name);
        $parent = $parent === '' ? '' : $this->existingFolder($parent);
        $path = $parent === '' ? $name : "$parent/$name";
        if (count(explode('/', $path)) > self::MAX_FOLDER_DEPTH) {
            throw new LouException('Folders can be nested three levels deep at most');
        }
        if (in_array($path, $this->folders(), true)) {
            throw new LouException('There is already a folder with that name');
        }
        $meta = $this->meta();
        $meta['folders'][] = $path;
        $this->save($meta);
        return $path;
    }

    /** Rename a folder (its subfolders and files move with it). Returns its new path. */
    public function renameFolder(string $folder, string $name): string
    {
        $folder = $this->existingFolder($folder);
        $name = self::folderName($name);
        $parent = str_contains($folder, '/') ? substr($folder, 0, (int) strrpos($folder, '/')) : '';
        $to = $parent === '' ? $name : "$parent/$name";
        if ($to === $folder) {
            return $to;
        }
        if (in_array($to, $this->folders(), true)) {
            throw new LouException('There is already a folder with that name');
        }
        $this->remap(fn (string $f): string => $f === $folder || str_starts_with($f, "$folder/") ? $to . substr($f, strlen($folder)) : $f);
        return $to;
    }

    /** Remove a folder and its subfolders. Their files stay, in the folder above. Returns how many files moved. */
    public function deleteFolder(string $folder): int
    {
        $folder = $this->existingFolder($folder);
        $parent = str_contains($folder, '/') ? substr($folder, 0, (int) strrpos($folder, '/')) : '';
        $moved = 0;
        $meta = $this->meta();
        $meta['folders'] = array_values(array_filter($this->folders(), fn ($f) => $f !== $folder && !str_starts_with($f, "$folder/")));
        foreach ($meta['files'] as $src => $m) {
            $f = (string) ($m['folder'] ?? '');
            if ($f === $folder || str_starts_with($f, "$folder/")) {
                $meta['files'][$src]['folder'] = $parent;
                $moved++;
            }
        }
        $this->save($meta);
        return $moved;
    }

    /** Put uploads into a folder ('' = no folder). @param list<string> $srcs */
    public function move(array $srcs, string $folder): int
    {
        $folder = $folder === '' ? '' : $this->existingFolder($folder);
        $meta = $this->meta();
        $n = 0;
        foreach ($srcs as $src) {
            $src = $this->src((string) $src);
            if (!self::isUpload($src)) {
                throw new LouException('Theme images cannot be moved into folders');
            }
            $meta['files'][$src] = ['folder' => $folder] + ($meta['files'][$src] ?? []);
            $n++;
        }
        $this->save($meta);
        return $n;
    }

    /** Remember a new upload: when it came and which folder it went into. */
    public function added(string $src, string $folder, string $at): void
    {
        $folder = $folder === '' ? '' : $this->existingFolder($folder);
        $meta = $this->meta();
        $meta['files'][$src] = ['folder' => $folder, 'added' => $at];
        $this->save($meta);
    }

    /** Delete an upload (theme images belong to the theme). */
    public function delete(string $src): void
    {
        $src = $this->src($src);
        if (!self::isUpload($src)) {
            throw new LouException('Theme images cannot be deleted here. Upload a new theme instead.');
        }
        if (!unlink($this->siteDir . $src)) {
            throw new LouException('The file could not be deleted');
        }
        $meta = $this->meta();
        if (isset($meta['files'][$src])) {
            unset($meta['files'][$src]);
            $this->save($meta);
        }
    }

    // ---------------------------------------------------------------- where a file is used

    /**
     * The site files that mention a file's address: content, menu and settings, and the theme's templates and
     * styles. @return list<string> site-relative paths
     */
    public function usage(string $src): array
    {
        $needles = self::needles('/' . ltrim($src, '/'));
        $out = [];
        foreach ($this->textFiles() as $rel) {
            if (self::mentions((string) file_get_contents($this->siteDir . '/' . $rel), $needles)) {
                $out[] = $rel;
            }
        }
        return $out;
    }

    /**
     * What a mention of a file looks like: its address, the same with JSON-escaped slashes, and for theme files
     * the path below assets/ too, as templates name them ($v->asset('img/x.png')) and styles (url(../img/x.png)).
     * @return list<string>
     */
    private static function needles(string $src): array
    {
        $out = [$src, str_replace('/', '\/', $src)];
        if (!self::isUpload($src)) {
            $out[] = substr($src, strlen('/assets/'));
        }
        return $out;
    }

    private static function mentions(string $text, array $needles): bool
    {
        foreach ($needles as $n) {
            if (str_contains($text, $n)) {
                return true;
            }
        }
        return false;
    }

    /**
     * How many site files mention each item (one pass over the text files), stored in each item as 'uses'.
     * @return list<array> the items with 'uses'
     */
    public function withUsage(array $items): array
    {
        $texts = [];
        foreach ($this->textFiles() as $rel) {
            $texts[] = (string) file_get_contents($this->siteDir . '/' . $rel);
        }
        foreach ($items as $k => $i) {
            $n = 0;
            $needles = self::needles($i['src']);
            foreach ($texts as $text) {
                $n += (int) self::mentions($text, $needles);
            }
            $items[$k]['uses'] = $n;
        }
        return $items;
    }

    /**
     * After an image was replaced by one of another size: the new width and height wherever content holds the
     * image as {src, width, height}, so pages keep the right proportions. @return list<string> files changed
     */
    public function updateDimensions(string $src, int $width, int $height): array
    {
        $changed = [];
        foreach ($this->textFiles() as $rel) {
            if (!str_starts_with($rel, 'content/') || !str_ends_with($rel, '.json')) {
                continue;
            }
            $file = $this->siteDir . '/' . $rel;
            $raw = (string) file_get_contents($file);
            if (!str_contains($raw, $src)) {
                continue;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                continue;
            }
            $hit = false;
            $walk = function (array $node) use (&$walk, &$hit, $src, $width, $height): array {
                if (($node['src'] ?? null) === $src && (isset($node['width']) || isset($node['height']))) {
                    if (($node['width'] ?? null) !== $width || ($node['height'] ?? null) !== $height) {
                        $node['width'] = $width;
                        $node['height'] = $height;
                        $hit = true;
                    }
                }
                foreach ($node as $k => $v) {
                    if (is_array($v)) {
                        $node[$k] = $walk($v);
                    }
                }
                return $node;
            };
            $data = $walk($data);
            if ($hit) {
                Fs::write($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                $changed[] = $rel;
            }
        }
        return $changed;
    }

    /** @return list<string> */
    private function textFiles(): array
    {
        $out = [];
        foreach (Fs::files($this->siteDir) as $rel) {
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            $ok = match (true) {
                str_starts_with($rel, 'content/'), str_starts_with($rel, 'collections/') => $ext === 'json',
                str_starts_with($rel, 'templates/')                                      => in_array($ext, ['php', 'html'], true),
                str_starts_with($rel, self::UPLOADS)                                     => false,
                str_starts_with($rel, 'assets/')                                         => in_array($ext, ['css', 'js'], true),
                default                                                                  => in_array($rel, ['config.php', 'menu.json', 'code.json', 'custom.css'], true),
            };
            if ($ok) {
                $out[] = $rel;
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- media.json

    /** @return array{folders: list<string>, files: array<string, array{folder?: string, added?: string}>} */
    private function meta(): array
    {
        if ($this->meta === null) {
            $file = $this->siteDir . '/' . self::FILE;
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $data = is_array($data) ? $data : [];
            $folders = array_values(array_filter(array_map('strval', is_array($data['folders'] ?? null) ? $data['folders'] : []),
                fn (string $f) => self::validFolderPath($f)));
            $files = [];
            foreach (is_array($data['files'] ?? null) ? $data['files'] : [] as $src => $m) {
                if (is_string($src) && is_array($m)) {
                    $files[$src] = array_intersect_key(array_map('strval', array_filter($m, 'is_scalar')), ['folder' => 1, 'added' => 1]);
                }
            }
            $this->meta = ['folders' => $folders, 'files' => $files];
        }
        return $this->meta;
    }

    private function save(array $meta): void
    {
        $folders = $meta['folders'];
        $this->meta = null;
        $this->meta = ['folders' => $folders, 'files' => []];
        $folders = $this->folders();
        // files that no longer exist, or whose entry says nothing, are dropped
        $files = [];
        foreach ($meta['files'] as $src => $m) {
            if (!is_file($this->siteDir . $src)) {
                continue;
            }
            $m = array_filter($m, fn ($v) => $v !== '');
            if (isset($m['folder']) && !in_array($m['folder'], $folders, true)) {
                unset($m['folder']);
            }
            if ($m) {
                $files[$src] = $m;
            }
        }
        ksort($files);
        $this->meta = ['folders' => $folders, 'files' => $files];
        $file = $this->siteDir . '/' . self::FILE;
        if ($folders === [] && $files === []) {
            if (is_file($file)) {
                unlink($file);
            }
            return;
        }
        Fs::write($file, json_encode($this->meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /** Change every folder path (folders and files) through $fn. */
    private function remap(callable $fn): void
    {
        $meta = $this->meta();
        $meta['folders'] = array_map($fn, $this->folders());
        foreach ($meta['files'] as $src => $m) {
            if (($m['folder'] ?? '') !== '') {
                $meta['files'][$src]['folder'] = $fn($m['folder']);
            }
        }
        $this->save($meta);
    }

    private function knownFolder(string $folder): string
    {
        return $folder !== '' && in_array($folder, $this->folders(), true) ? $folder : '';
    }

    private function existingFolder(string $folder): string
    {
        if (!in_array($folder, $this->folders(), true)) {
            throw new LouException('There is no such folder');
        }
        return $folder;
    }

    private static function folderName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 60 || str_contains($name, '/') || str_starts_with($name, ':') || preg_match('/[\x00-\x1f\\\\]/', $name)) {
            throw new LouException('A folder name is 1 to 60 characters, without slashes');
        }
        return $name;
    }

    private static function validFolderPath(string $path): bool
    {
        $parts = explode('/', $path);
        if (count($parts) > self::MAX_FOLDER_DEPTH) {
            return false;
        }
        foreach ($parts as $p) {
            try {
                if (self::folderName($p) !== $p) {
                    return false;
                }
            } catch (LouException) {
                return false;
            }
        }
        return true;
    }
}
