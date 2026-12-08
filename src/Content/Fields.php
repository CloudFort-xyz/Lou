<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\LouException;
use Lou\Support\Html;

/**
 * A field schema: the typed fields of a collection's entries or a taxonomy's terms (custom fields).
 *
 *   "fields": {
 *     "date":  { "type": "date", "required": true, "translate": false },
 *     "lead":  { "type": "textarea", "max": 300, "label": { "en": "Lead", "hu": "Bevezető" } },
 *     "facts": { "type": "list", "fields": { "label": { "type": "text" }, "value": { "type": "text" } } },
 *     "hero":  { "type": "group", "fields": { "title": "text", "image": "image" } },
 *     "photo": { "type": "image", "ratio": "4:3" },
 *     "clip":  { "type": "oembed", "providers": ["youtube", "vimeo"] },
 *     "price_list": { "type": "file", "accept": ["pdf"] }
 *   }
 *
 * A list is repeated rows; a group is one object with named fields (hero.title), as page templates often use.
 *
 * The same checks run for every write (assistants, the admin, FTP edits) because they run when the site loads.
 * check() reports problems (block a preview and Review) and notes (unknown keys: kept, reported as warnings).
 */
final class Fields
{
    public const TYPES = ['text', 'textarea', 'rich', 'number', 'date', 'datetime', 'boolean', 'select', 'image',
        'gallery', 'link', 'url', 'email', 'entry', 'list', 'group', 'video', 'file', 'oembed', 'html'];
    private const KEYS = ['type', 'label', 'help', 'required', 'translate', 'options', 'multiple', 'min', 'max', 'step',
        'collection', 'fields', 'default', 'accept', 'providers', 'ratio'];
    /** An image shape such as "16:9" or "1.91:1" (an image field's "ratio", $v->image(ratio: …)): width:height. */
    public const RATIO_RE = '/^(?!0+(\.0+)?:)\d{1,4}(\.\d{1,3})?:(?!0+(\.0+)?$)\d{1,4}(\.\d{1,3})?$/';
    /** Video files a video field may point to (stored as uploaded, not converted). */
    public const VIDEO_TYPES = ['mp4', 'webm', 'ogv', 'mov'];
    /** Downloads a file field may point to: documents, spreadsheets, slides, archives and audio. Never markup or code. */
    public const FILE_TYPES = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv',
        'zip', 'mp3', 'm4a', 'ogg', 'wav', 'epub'];
    private const NAME_RE = '/^[a-z][a-z0-9_]{0,39}$/';
    private const MAX_DEPTH = 3;

    /** @param array<string, array<string, mixed>> $defs name => definition (validated) */
    private function __construct(public readonly array $defs)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /** @param mixed $raw the "fields" object of a definition file; $where names it in errors */
    public static function parse(mixed $raw, string $where, int $depth = 1): self
    {
        if ($raw === null) {
            return self::none();
        }
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            throw new LouException("$where: \"fields\" must be an object of field name => definition");
        }
        $defs = [];
        foreach ($raw as $name => $def) {
            $name = (string) $name;
            $at = "$where, field '$name'";
            if (!preg_match(self::NAME_RE, $name)) {
                throw new LouException("$at: field names use lowercase letters, digits and _ and start with a letter");
            }
            if (is_string($def)) {
                $def = ['type' => $def]; // "lead": "textarea"
            }
            if (!is_array($def)) {
                throw new LouException("$at: expected an object such as {\"type\": \"text\"}");
            }
            $type = (string) ($def['type'] ?? '');
            if (!in_array($type, self::TYPES, true)) {
                throw new LouException("$at: unknown type '$type' (known: " . implode(', ', self::TYPES) . ')');
            }
            if ($unknown = array_diff(array_keys($def), self::KEYS)) {
                throw new LouException("$at: unknown key " . implode(', ', $unknown) . ' (known: ' . implode(', ', self::KEYS) . ')');
            }
            if ($type === 'select') {
                $options = $def['options'] ?? null;
                if (!is_array($options) || $options === []) {
                    throw new LouException("$at: a select needs \"options\": a list of values, or value => label");
                }
            }
            if ($type === 'entry' && !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) ($def['collection'] ?? ''))) {
                throw new LouException("$at: an entry field needs \"collection\": the id of the collection it links to");
            }
            if (isset($def['accept'])) {
                if ($type !== 'file' || !is_array($def['accept']) || $def['accept'] === [] || !array_is_list($def['accept'])
                    || array_diff(array_map('strval', $def['accept']), self::FILE_TYPES)) {
                    throw new LouException("$at: \"accept\" is for file fields: a list of file types out of " . implode(', ', self::FILE_TYPES));
                }
            }
            if (isset($def['ratio']) && ($type !== 'image' || !is_string($def['ratio']) || !preg_match(self::RATIO_RE, $def['ratio']))) {
                throw new LouException("$at: \"ratio\" is for image fields: the shape the design shows it at, such as \"16:9\" or \"1:1\"");
            }
            if (isset($def['providers'])) {
                if ($type !== 'oembed' || !is_array($def['providers']) || $def['providers'] === [] || !array_is_list($def['providers'])
                    || array_diff(array_map('strval', $def['providers']), array_keys(Embeds::PROVIDERS))) {
                    throw new LouException("$at: \"providers\" is for oembed fields: a list out of " . implode(', ', array_keys(Embeds::PROVIDERS)));
                }
            }
            if ($type === 'list' || $type === 'group') {
                if ($depth >= self::MAX_DEPTH) {
                    throw new LouException("$at: lists and groups can be nested " . (self::MAX_DEPTH - 1) . ' levels deep at most');
                }
                $def['fields'] = self::parse($def['fields'] ?? null, $at, $depth + 1)->defs;
                if ($def['fields'] === []) {
                    throw new LouException($type === 'list' ? "$at: a list needs \"fields\" for its rows" : "$at: a group needs \"fields\"");
                }
            }
            foreach (['min', 'max', 'step'] as $k) {
                if (isset($def[$k]) && !is_int($def[$k]) && !is_float($def[$k])) {
                    throw new LouException("$at: \"$k\" must be a number");
                }
            }
            $defs[$name] = $def;
        }
        return new self($defs);
    }

    public function has(string $name): bool
    {
        return isset($this->defs[$name]);
    }

    /** Whether a field is the same in every language (kept in shared.json). */
    public function shared(string $name): bool
    {
        return isset($this->defs[$name]) && ($this->defs[$name]['translate'] ?? true) === false;
    }

    /** @return list<string> names of the fields kept in shared.json */
    public function sharedNames(): array
    {
        return array_values(array_filter(array_keys($this->defs), fn ($n) => $this->shared($n)));
    }

    /** The label of a field in a language: label.<lang>, else label.en, a plain label, or the name. */
    public static function label(array $def, string $name, string $lang): string
    {
        $l = $def['label'] ?? null;
        if (is_string($l) && $l !== '') {
            return $l;
        }
        if (is_array($l)) {
            return (string) ($l[$lang] ?? $l['en'] ?? reset($l) ?: $name);
        }
        return ucfirst(str_replace('_', ' ', $name));
    }

    /** Allowed values of a select: value => label (in $lang when the labels are translated). @return array<string, string> */
    public static function options(array $def, string $lang = 'en'): array
    {
        $out = [];
        foreach ((array) ($def['options'] ?? []) as $k => $v) {
            if (is_int($k) && is_scalar($v)) {
                $out[(string) $v] = (string) $v;
            } else {
                $out[(string) $k] = is_array($v) ? (string) ($v[$lang] ?? $v['en'] ?? reset($v)) : (string) $v;
            }
        }
        return $out;
    }

    /**
     * Checks values against the schema. $exists answers whether a link target exists: ('page', id) or ('entry', "collection/id").
     *
     * @param array<string, mixed> $values
     * @param callable(string, string): bool $exists
     * @return array{problems: list<string>, notes: list<string>}
     */
    public function check(array $values, string $where, callable $exists): array
    {
        $problems = [];
        $notes = [];
        $this->walk($this->defs, $values, $where, '', $exists, $problems, $notes);
        return ['problems' => $problems, 'notes' => $notes];
    }

    /**
     * Cleans values written by an assistant or a form before they are saved: rich text is sanitised, text
     * fields lose tags, numbers sent as strings become numbers and "true"/"false" become booleans. Unknown keys stay.
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function clean(array $values): array
    {
        return self::cleanWith($this->defs, $values);
    }

    private static function cleanWith(array $defs, array $values): array
    {
        foreach ($values as $name => $v) {
            $def = $defs[$name] ?? null;
            if ($def === null || $v === null) {
                continue;
            }
            $values[$name] = match ($def['type']) {
                'text', 'url', 'email' => is_string($v) ? trim(preg_replace('/\s+/u', ' ', Html::stripTags($v)) ?? '') : $v,
                'textarea'  => is_string($v) ? trim(Html::stripTags($v)) : $v,
                'rich'      => is_string($v) ? Html::sanitise($v) : $v,
                'html'      => is_string($v) ? Html::markup($v) : $v,
                'oembed'    => is_string($v) ? ['url' => trim($v)] : (is_array($v) && isset($v['title']) && is_string($v['title'])
                    ? ['title' => trim(preg_replace('/\s+/u', ' ', Html::stripTags($v['title'])) ?? '')] + $v : $v),
                'file'      => is_array($v) && isset($v['label']) && is_string($v['label'])
                    ? ['label' => trim(preg_replace('/\s+/u', ' ', Html::stripTags($v['label'])) ?? '')] + $v : $v,
                'number'    => is_string($v) && is_numeric($v) ? $v + 0 : $v,
                'boolean'   => is_string($v) && in_array($v, ['true', 'false', '1', '0'], true) ? in_array($v, ['true', '1'], true) : $v,
                'list'      => is_array($v) && array_is_list($v)
                    ? array_map(fn ($row) => is_array($row) ? self::cleanWith($def['fields'], $row) : $row, $v) : $v,
                'group'     => is_array($v) && !array_is_list($v) ? self::cleanWith($def['fields'], $v) : $v,
                'image'     => is_array($v) ? self::cleanImage($v) : $v,
                'gallery'   => is_array($v) && array_is_list($v) ? array_map(fn ($i) => is_array($i) ? self::cleanImage($i) : $i, $v) : $v,
                default     => $v,
            };
        }
        return $values;
    }

    private static function cleanImage(array $img): array
    {
        if (isset($img['alt']) && is_string($img['alt'])) {
            $img['alt'] = trim(preg_replace('/\s+/u', ' ', Html::stripTags($img['alt'])) ?? '');
        }
        return $img;
    }

    /** @param array<string, array<string, mixed>> $defs */
    private function walk(array $defs, array $values, string $where, string $prefix, callable $exists, array &$problems, array &$notes): void
    {
        foreach ($defs as $name => $def) {
            $path = $prefix . $name;
            $v = $values[$name] ?? null;
            if (self::isEmpty($v)) {
                if (!empty($def['required'])) {
                    $problems[] = "$where: '$path' is required";
                }
                continue;
            }
            if (($p = $this->value($def, $v, $path, $exists, $where, $problems, $notes)) !== null) {
                $problems[] = "$where: '$path' $p";
            }
        }
        foreach (array_diff(array_keys($values), array_keys($defs)) as $extra) {
            $notes[] = "$where: '$prefix$extra' is not in the schema (kept, but editors won't see it in the form)";
        }
    }

    /** @return string|null what's wrong with one value, null when it fits */
    private function value(array $def, mixed $v, string $path, callable $exists, string $where, array &$problems, array &$notes): ?string
    {
        $type = $def['type'];
        $multiple = !empty($def['multiple']);
        switch ($type) {
            case 'text':
            case 'textarea':
            case 'rich':
            case 'html':
                if (!is_string($v)) {
                    return 'must be text';
                }
                if (isset($def['max']) && mb_strlen($type === 'rich' || $type === 'html' ? strip_tags($v) : $v) > $def['max']) {
                    return "is longer than {$def['max']} characters";
                }
                return null;
            case 'number':
                if (!is_int($v) && !is_float($v)) {
                    return 'must be a number';
                }
                if (isset($def['min']) && $v < $def['min']) {
                    return "must be at least {$def['min']}";
                }
                if (isset($def['max']) && $v > $def['max']) {
                    return "must be at most {$def['max']}";
                }
                return null;
            case 'date':
                return is_string($v) && self::validDate($v) ? null : 'must be a date like 2026-12-31';
            case 'datetime':
                return is_string($v) && preg_match('/^(\d{4}-\d\d-\d\d)T\d\d:\d\d(:\d\d)?(Z|[+-]\d\d:\d\d)?$/', $v, $m) && self::validDate($m[1])
                    ? null : 'must be a date and time like 2026-12-31T09:30';
            case 'boolean':
                return is_bool($v) ? null : 'must be true or false';
            case 'select':
                $allowed = array_keys(self::options($def));
                $list = $multiple ? $v : [$v];
                if (!is_array($list) || !array_is_list($list)) {
                    return 'must be a list of values';
                }
                foreach ($list as $one) {
                    if (!is_scalar($one) || !in_array((string) $one, array_map('strval', $allowed), true)) {
                        return 'must be one of: ' . implode(', ', $allowed);
                    }
                }
                return null;
            case 'image':
                return self::imageProblem($v);
            case 'gallery':
                if (!is_array($v) || !array_is_list($v)) {
                    return 'must be a list of images';
                }
                foreach ($v as $i => $img) {
                    if (($p = self::imageProblem($img)) !== null) {
                        return "item $i $p";
                    }
                }
                return null;
            case 'video':
                if (!is_array($v) || !is_string($v['src'] ?? null)) {
                    return 'must be a video: {"src": "/assets/….mp4", "poster": {"src": "/assets/….webp"}}';
                }
                if (($p = self::assetProblem($v['src'], self::VIDEO_TYPES)) !== null) {
                    return $p;
                }
                return isset($v['poster']) && ($p = self::imageProblem($v['poster'])) !== null ? "poster $p" : null;
            case 'file':
                if (!is_array($v) || !is_string($v['src'] ?? null)) {
                    return 'must be a file: {"src": "/assets/….pdf", "label": "…"}';
                }
                if (isset($v['label']) && !is_string($v['label'])) {
                    return 'label must be text';
                }
                return self::assetProblem($v['src'], isset($def['accept']) ? array_map('strval', $def['accept']) : self::FILE_TYPES);
            case 'oembed':
                if (!is_array($v) || !is_string($v['url'] ?? null)) {
                    return 'must be {"url": "https://…"} (a YouTube, Vimeo, Spotify or SoundCloud address), with an optional "title"';
                }
                $embed = Embeds::parse($v['url']);
                if ($embed === null) {
                    return 'must be a YouTube, Vimeo, Spotify or SoundCloud address';
                }
                if (isset($def['providers']) && !in_array($embed['provider'], $def['providers'], true)) {
                    return 'must be from ' . implode(', ', array_map(fn ($p) => Embeds::PROVIDERS[$p]['name'], $def['providers']));
                }
                return isset($v['title']) && !is_string($v['title']) ? 'title must be text' : null;
            case 'link':
                if (!is_array($v) || (!isset($v['page']) && !isset($v['href']))) {
                    return 'must be {"page": "<page id>"} or {"href": "https://…"}, with an optional "label"';
                }
                if (isset($v['page']) && (!is_string($v['page']) || !$exists('page', $v['page']))) {
                    return 'links to a page that doesn\'t exist';
                }
                if (isset($v['href']) && (!is_string($v['href']) || !self::validUrl($v['href']))) {
                    return 'must be an https:// address, a mailto:/tel: link or a path starting with /';
                }
                return null;
            case 'url':
                return is_string($v) && self::validUrl($v) ? null : 'must be an https:// address or a path starting with /';
            case 'email':
                return is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL) ? null : 'must be an email address';
            case 'entry':
                $list = $multiple ? $v : [$v];
                if (!is_array($list) || !array_is_list($list)) {
                    return 'must be a list of entry ids';
                }
                foreach ($list as $one) {
                    if (!is_string($one) || !$exists('entry', $def['collection'] . '/' . $one)) {
                        return "links to an entry that isn't in '{$def['collection']}': " . (is_string($one) ? $one : json_encode($one));
                    }
                }
                return null;
            case 'group':
                if (!is_array($v) || array_is_list($v)) {
                    return 'must be an object with the fields ' . implode(', ', array_keys($def['fields']));
                }
                $this->walk($def['fields'], $v, $where, "$path.", $exists, $problems, $notes);
                return null;
            case 'list':
                if (!is_array($v) || !array_is_list($v)) {
                    return 'must be a list of objects';
                }
                if (isset($def['min']) && count($v) < $def['min']) {
                    return "needs at least {$def['min']} items";
                }
                if (isset($def['max']) && count($v) > $def['max']) {
                    return "can have at most {$def['max']} items";
                }
                foreach ($v as $i => $row) {
                    if (!is_array($row) || ($row !== [] && array_is_list($row))) {
                        return "item $i must be an object";
                    }
                    $this->walk($def['fields'], $row, $where, "$path.$i.", $exists, $problems, $notes);
                }
                return null;
        }
        return null;
    }

    private static function imageProblem(mixed $v): ?string
    {
        if (!is_array($v) || !is_string($v['src'] ?? null)) {
            return 'must be an image: {"src": "/assets/…", "alt": "…"}';
        }
        if ($v['src'] !== '' && !str_starts_with($v['src'], '/assets/')) {
            return 'must point to a file under /assets/';
        }
        return null;
    }

    /** @param list<string> $types allowed file extensions */
    private static function assetProblem(string $src, array $types): ?string
    {
        if (!str_starts_with($src, '/assets/') || str_contains($src, '..')) {
            return 'must point to a file under /assets/';
        }
        $ext = strtolower(pathinfo(parse_url($src, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
        return in_array($ext, $types, true) ? null : 'must be one of these file types: ' . implode(', ', $types);
    }

    public static function isEmpty(mixed $v): bool
    {
        return $v === null || $v === '' || $v === [] || (is_array($v) && array_key_exists('src', $v) && $v['src'] === '' && count($v) <= 2)
            || (is_array($v) && array_key_exists('url', $v) && $v['url'] === '' && count($v) <= 2);
    }

    public static function validDate(string $s): bool
    {
        return (bool) preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function validUrl(string $s): bool
    {
        return (bool) preg_match('#^(https?://[^\s"<>]+|mailto:[^\s"<>]+|tel:[0-9+() \-]+|/[^\s"<>]*)$#i', $s)
            && !str_starts_with($s, '//');
    }
}
