<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\Content\Fields;
use Lou\LouException;

/**
 * Turns the entry form (views/entry.php) back into field values for EntryTools::save().
 *
 * Inputs are named f[<field>] (nested for list rows: f[facts][0][label]); images post their current src, an alt
 * text and a "remove" box, plus an upload named file__<path> (path parts joined by "__", so f[facts][0][photo]
 * uploads as file__facts__0__photo). An empty value becomes null, which removes the field. List rows whose inputs
 * are all empty (the spare row at the end) are dropped, and so are rows with their "remove" box ticked.
 */
final class EntryForm
{
    /**
     * @param \Closure(array, ?array): ?array $upload turns one $_FILES item into an image value ({src, width, height}), or null without
     *        a file; the second argument is the crop sent with it (ImageProcessor::crop()), or null
     * @param (\Closure(array, string, ?array): ?array)|null $uploadFile the same for videos and downloads: ($file, 'video'|'file',
     *        accepted types or null) → {src, size, type} (FileUpload::process)
     * @param (\Closure(string, string): array)|null $media a file picked from the Media library (the field's "media" input, or
     *        "_media" for a gallery): ($src, 'image'|'video'|'file', crop or null) → {src, width?, height?, size?}; throws when it
     *        doesn't fit. A cropped image comes back as a new file.
     */
    public function __construct(private readonly array $files, private readonly \Closure $upload, private readonly ?\Closure $uploadFile = null,
        private readonly ?\Closure $media = null)
    {
    }

    /**
     * @param array<string, array<string, mixed>> $defs  Fields::$defs
     * @param array<string, mixed>                $posted the f[...] values
     * @return array<string, mixed> name => value (null = remove)
     */
    public function values(array $defs, array $posted, string $prefix = ''): array
    {
        $out = [];
        foreach ($defs as $name => $def) {
            $out[$name] = $this->value($def, $posted[$name] ?? null, $prefix . $name);
        }
        return $out;
    }

    private function value(array $def, mixed $raw, string $path): mixed
    {
        $multiple = !empty($def['multiple']);
        switch ($def['type']) {
            case 'text':
            case 'url':
            case 'email':
            case 'textarea':
            case 'rich':
            case 'html':
            case 'date':
                $v = is_string($raw) ? trim($raw) : '';
                return $v === '' ? null : $v;
            case 'datetime':
                $v = is_string($raw) ? trim($raw) : '';
                return $v === '' ? null : (strlen($v) === 16 ? $v : substr($v, 0, 19));
            case 'number':
                $v = is_string($raw) ? str_replace(',', '.', trim($raw)) : '';
                if ($v === '') {
                    return null;
                }
                if (!is_numeric($v)) {
                    throw new LouException("'$path' must be a number");
                }
                return str_contains($v, '.') ? (float) $v : (int) $v;
            case 'boolean':
                return is_array($raw) ? in_array('1', $raw, true) : $raw === '1';
            case 'select':
            case 'entry':
                if ($multiple) {
                    $list = array_values(array_filter(is_array($raw) ? array_map('strval', $raw) : [], fn ($v) => $v !== ''));
                    return $list === [] ? null : $list;
                }
                return is_string($raw) && $raw !== '' ? $raw : null;
            case 'link':
                $raw = is_array($raw) ? $raw : [];
                $label = trim((string) ($raw['label'] ?? ''));
                $link = trim((string) ($raw['page'] ?? '')) !== '' ? ['page' => trim((string) $raw['page'])]
                    : (trim((string) ($raw['href'] ?? '')) !== '' ? ['href' => trim((string) $raw['href'])] : null);
                return $link === null ? null : $link + ($label !== '' ? ['label' => $label] : []);
            case 'image':
                return $this->image(is_array($raw) ? $raw : [], $this->file($path));
            case 'oembed':
                $raw = is_array($raw) ? $raw : ['url' => $raw];
                $url = trim((string) ($raw['url'] ?? ''));
                $title = trim((string) ($raw['title'] ?? ''));
                return $url === '' ? null : ['url' => $url] + ($title !== '' ? ['title' => $title] : []);
            case 'video':
                $raw = is_array($raw) ? $raw : [];
                if (!empty($raw['remove'])) {
                    return null;
                }
                $up = $this->uploadKind($path, 'video', null) ?? $this->picked($raw['media'] ?? null, 'video');
                $src = $up['src'] ?? trim((string) ($raw['src'] ?? ''));
                if ($src === '') {
                    return null;
                }
                $out = ['src' => $src];
                $poster = $this->image(is_array($raw['poster'] ?? null) ? $raw['poster'] + ['alt' => ''] : [], $this->file("$path.poster"));
                if ($poster !== null) {
                    unset($poster['alt']);
                    $out['poster'] = $poster;
                }
                return $out;
            case 'file':
                $raw = is_array($raw) ? $raw : [];
                if (!empty($raw['remove'])) {
                    return null;
                }
                $accept = isset($def['accept']) ? array_map('strval', $def['accept']) : null;
                $up = $this->uploadKind($path, 'file', $accept);
                if ($up === null && ($up = $this->picked($raw['media'] ?? null, 'file')) !== null && $accept !== null && !in_array($up['type'], $accept, true)) {
                    throw new LouException("'$path': this type of file is not allowed here");
                }
                $src = $up['src'] ?? trim((string) ($raw['src'] ?? ''));
                if ($src === '') {
                    return null;
                }
                $label = trim((string) ($raw['label'] ?? ''));
                $size = $up['size'] ?? (ctype_digit((string) ($raw['size'] ?? '')) ? (int) $raw['size'] : null);
                return ['src' => $src] + ($label !== '' ? ['label' => $label] : []) + ($size !== null ? ['size' => $size] : []);
            case 'gallery':
                $out = [];
                foreach (is_array($raw) ? $raw : [] as $item) {
                    if (is_array($item) && ($img = $this->image($item, null)) !== null) {
                        $out[] = $img;
                    }
                }
                foreach ($this->fileList($path) as $file) {
                    if (($img = ($this->upload)($file)) !== null) {
                        $out[] = $img + ['alt' => ''];
                    }
                }
                if (is_array($raw) && ($img = $this->picked($raw['_media'] ?? null, 'image')) !== null) {
                    $out[] = ['src' => $img['src'], 'alt' => ''] + array_intersect_key($img, ['width' => 1, 'height' => 1]);
                }
                return $out === [] ? null : $out;
            case 'group':
                $values = array_filter($this->values($def['fields'], is_array($raw) ? $raw : [], "$path."), fn ($v) => $v !== null);
                return $values === [] ? null : $values;
            case 'list':
                $rows = [];
                foreach (is_array($raw) ? $raw : [] as $i => $row) {
                    if (!is_array($row) || !empty($row['_remove'])) {
                        continue;
                    }
                    $values = $this->values($def['fields'], $row, "$path.$i.");
                    $values = array_filter($values, fn ($v) => $v !== null && $v !== false);
                    if ($values !== []) {
                        $rows[] = $values;
                    }
                }
                return $rows === [] ? null : $rows;
        }
        return null;
    }

    /** @param array<string, mixed>|null $file */
    private function image(array $raw, ?array $file): ?array
    {
        if (!empty($raw['remove'])) {
            return null;
        }
        // the crop box's rectangle ("crop"): for a new file, a picked one, or the current image (sent as "media" by the crop box)
        $crop = ImageProcessor::crop(is_string($raw['crop'] ?? null) ? $raw['crop'] : '');
        $img = $file !== null ? ($this->upload)($file, $crop) : null;
        $img ??= $this->picked($raw['media'] ?? null, 'image', $crop);
        $src = $img['src'] ?? trim((string) ($raw['src'] ?? ''));
        if ($src === '') {
            return null;
        }
        $out = ['src' => $src, 'alt' => trim((string) ($raw['alt'] ?? ''))];
        foreach (['width', 'height'] as $k) {
            if (isset($img[$k])) {
                $out[$k] = (int) $img[$k];
            } elseif (isset($raw[$k]) && ctype_digit((string) $raw[$k])) {
                $out[$k] = (int) $raw[$k];
            }
        }
        return $out;
    }

    /** A file chosen in the Media picker, or null when none was. */
    /** @param array{0: float, 1: float, 2: float, 3: float}|null $crop */
    private function picked(mixed $src, string $kind, ?array $crop = null): ?array
    {
        $src = is_string($src) ? trim($src) : '';
        if ($src === '') {
            return null;
        }
        if ($this->media === null) {
            throw new LouException('Files from Media cannot be used here');
        }
        return $crop !== null ? ($this->media)($src, $kind, $crop) : ($this->media)($src, $kind);
    }

    /** @return array{src: string, size: int, type: string}|null the stored video or download, null without an upload */
    private function uploadKind(string $path, string $kind, ?array $accept): ?array
    {
        $file = $this->file($path);
        if ($file === null) {
            return null;
        }
        if ($this->uploadFile === null) {
            throw new LouException("'$path': files can't be uploaded here");
        }
        return ($this->uploadFile)($file, $kind, $accept);
    }

    /** The upload for a path, if one was chosen. */
    private function file(string $path): ?array
    {
        $f = $this->files['file__' . str_replace('.', '__', $path)] ?? null;
        return is_array($f) && is_string($f['tmp_name'] ?? null) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE ? $f : null;
    }

    /** The uploads of a multiple file input (name[]), as single $_FILES items. @return list<array> */
    private function fileList(string $path): array
    {
        $f = $this->files['file__' . str_replace('.', '__', $path)] ?? null;
        if (!is_array($f) || !is_array($f['tmp_name'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($f['tmp_name'] as $i => $tmp) {
            if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $out[] = ['name' => $f['name'][$i] ?? 'image', 'tmp_name' => $tmp, 'error' => $f['error'][$i] ?? 0];
            }
        }
        return $out;
    }

    /** The label of a field in the admin's language (Fields::label with the admin language, then English). */
    public static function label(array $def, string $name, string $lang): string
    {
        return Fields::label($def, $name, $lang);
    }
}
