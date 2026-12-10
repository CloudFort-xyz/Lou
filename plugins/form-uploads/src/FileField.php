<?php

declare(strict_types=1);

namespace Lou\Plugin\FormUploads;

use Lou\Admin\ImageProcessor;
use Lou\App;
use Lou\Captcha\Protection;
use Lou\Db\Database;
use Lou\Env;
use Lou\Http\Request;
use Lou\LouException;
use Lou\Plugin\Forms\FieldType;
use Lou\Plugin\Forms\FormRun;
use Lou\Problems\ProblemLog;

/**
 * The "file" field type for forms: 'cv' => 'file|required|types:pdf,docx|max_kb:5000', 'photos' => 'file|types:images|count:3'.
 *
 * validate() runs after Forms' spam checks and before anything is stored: count, size, the storage quota and the
 * visitor's daily budget, then Inspector's checks of each file. Images are re-encoded here (GD: EXIF/GPS and anything
 * hidden in the file are gone, the original is thrown away). store() moves the files into var/plugins/form-uploads/<id>/
 * once the submission has its id, and the submission keeps "name (size)" for the field, which is also what emails show.
 */
final class FileField implements FieldType
{
    public const IMAGE_MAX_WIDTH = 2560;
    /** what a part's own headers add to a multipart body, per file */
    private const PART_OVERHEAD = 2048;

    private ?Files $files = null;
    /** @var list<string> temp files made by validate(), removed at the end of the request unless store() took them */
    private static array $temp = [];

    public function __construct(private readonly ?App $app = null, private readonly ?int $now = null)
    {
    }

    public function maxBytes(array $rules): int
    {
        $r = Rules::parse($rules);
        return $r->count * ($r->maxBytes + self::PART_OVERHEAD);
    }

    public function validate(string $field, array $rules, Request $req): array
    {
        $r = Rules::parse($rules);
        $app = $this->app ?? throw new LouException('The file field needs the site');
        if ($r->ignored) {
            ProblemLog::for($app)->record('form-upload-rules', 'form-uploads', "File field '$field' lists types or rules Lou doesn't accept: " . implode(', ', $r->ignored), ['field' => $field]);
        }
        $uploads = self::uploads($req->files[$field] ?? null);
        if (!$uploads) {
            return [[], $r->required ? ['form.error.required', []] : null];
        }
        // files only come with the spam checks on: the signed timestamp token (forms.js) and a security check
        $form = $req->input('form');
        if ((new Protection($app))->formCaptcha($form) === null) {
            ProblemLog::for($app)->record('form-uploads-unprotected', 'form-uploads', "Form '$form' has file fields but no security check, so it takes no files. Choose one in Settings → Spam protection.", ['form' => $form]);
            return [[], ['form.error.uploads_paused', []]];
        }
        if ($req->input('_token') === '') {
            return [[], ['form.error.captcha', []]];
        }
        if (count($uploads) > $r->count) {
            return [[], ['form.error.file_count', ['n' => $r->count]]];
        }
        $mb = round($r->maxBytes / 1048576, 1);
        $total = 0;
        foreach ($uploads as $u) {
            if (in_array($u['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $u['size'] > $r->maxBytes) {
                return [[], ['form.error.file_size', ['mb' => min($mb, self::phpLimitMb())]]];
            }
            if ($u['error'] !== UPLOAD_ERR_OK || $u['size'] <= 0 || !is_file($u['tmp'])
                || (PHP_SAPI !== 'cli' && !is_uploaded_file($u['tmp']))) {
                return [[], ['form.error.file_failed', []]];
            }
            $total += $u['size'];
        }

        $files = $this->files();
        $now = $this->now ?? time();
        if ($files->used() + $total > $files->quota()) {
            ProblemLog::for($app)->record('form-uploads-full', 'form-uploads', 'Form uploads are paused: the storage quota is full (Form uploads page).');
            return [[], ['form.error.uploads_paused', []]];
        }
        $budget = $files->settings()['visitor_mb'] * 1048576;
        if ($files->sentBy(self::ipHash($app, $req->ip), $now - 86400) + $total > $budget) {
            return [[], ['form.error.rate', []]];
        }

        $out = [];
        foreach ($uploads as $u) {
            try {
                $ext = Inspector::check($u['tmp'], $u['name'], $r->types);
            } catch (Refused $e) {
                return [[], [$e->key, $e->params + ['types' => $r->typeList(), 'mb' => $mb]]];
            }
            $item = ['path' => $u['tmp'], 'ext' => $ext, 'bytes' => $u['size'], 'uploaded' => PHP_SAPI !== 'cli', 'width' => null, 'height' => null];
            if (Rules::TYPES[$ext] === 'image') {
                try {
                    $tmp = $files->ensureDir('.tmp') . '/' . bin2hex(random_bytes(8));
                    $img = (new ImageProcessor(self::IMAGE_MAX_WIDTH))->processTo($u['tmp'], $tmp);
                } catch (LouException) {
                    return [[], ['form.error.file_type', ['types' => $r->typeList(), 'mb' => $mb]]];
                }
                $path = dirname($tmp) . '/' . $img['file'];
                self::forget($path);
                $item = ['path' => $path, 'ext' => strtolower(pathinfo($img['file'], PATHINFO_EXTENSION)), 'bytes' => (int) filesize($path),
                    'uploaded' => false, 'width' => $img['width'], 'height' => $img['height']];
            }
            $item['name'] = Names::clean($u['name'], $item['ext']);
            $out[] = $item;
        }
        return [$out, null];
    }

    public function store(FormRun $run, string $field, mixed $value): string
    {
        if (!is_array($value) || !$value) {
            return '';
        }
        $files = $this->files($run->db);
        $rows = $files->save($run->id, $field, $value, $run->time);
        foreach ($value as $f) {
            self::$temp = array_values(array_diff(self::$temp, [$f['path']]));
        }
        if (random_int(1, 50) === 1) {
            $files->cleanup($run->time);
        }
        $lines = array_map(static fn (array $r): string => $r['name'] . ' (' . Names::size((int) $r['bytes']) . ')', $rows);
        return implode("\n", $lines);
    }

    private function files(?Database $db = null): Files
    {
        if ($this->files === null || ($db !== null && $this->files->db !== $db)) {
            $app = $this->app ?? throw new LouException('The file field needs the site');
            $this->files = new Files($app, $db ?? new Database($app->databaseFile()));
        }
        return $this->files;
    }

    /**
     * $_FILES[field] as a list, for name="cv" and name="photos[]" alike; empty file inputs left out.
     * @return list<array{name: string, tmp: string, size: int, error: int}>
     */
    public static function uploads(mixed $entry): array
    {
        if (!is_array($entry) || !isset($entry['name'], $entry['tmp_name'], $entry['error'])) {
            return [];
        }
        $out = [];
        $names = (array) $entry['name'];
        foreach ($names as $i => $name) {
            $error = (int) ((array) $entry['error'])[$i];
            if ($error === UPLOAD_ERR_NO_FILE || is_array($name)) {
                continue;
            }
            $out[] = ['name' => (string) $name, 'tmp' => (string) (((array) $entry['tmp_name'])[$i] ?? ''),
                'size' => (int) (((array) ($entry['size'] ?? []))[$i] ?? 0), 'error' => $error];
        }
        return $out;
    }

    /** The same keyed hash of the visitor's IP that Forms stores with each submission. */
    public static function ipHash(App $app, string $ip): string
    {
        return substr(hash_hmac('sha256', $ip, Env::load($app)->appKey()), 0, 32);
    }

    /** The largest file PHP itself accepts, in MB (upload_max_filesize, post_max_size). */
    public static function phpLimitMb(): float
    {
        $limits = array_filter([self::iniBytes((string) ini_get('upload_max_filesize')), self::iniBytes((string) ini_get('post_max_size'))]);
        return $limits ? round(min($limits) / 1048576, 1) : 1024.0;
    }

    /** "8M" → 8388608; 0 for none. */
    public static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || !preg_match('/^(\d+)\s*([KMG]?)/i', $v, $m)) {
            return 0;
        }
        return (int) $m[1] * match (strtoupper($m[2])) { 'G' => 1073741824, 'M' => 1048576, 'K' => 1024, default => 1 };
    }

    /** Removes a temp file at the end of the request, unless store() took it. */
    private static function forget(string $path): void
    {
        if (!self::$temp) {
            register_shutdown_function(static function (): void {
                foreach (self::$temp as $f) {
                    @unlink($f);
                }
            });
        }
        self::$temp[] = $path;
    }
}
