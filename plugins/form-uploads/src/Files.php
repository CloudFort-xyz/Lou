<?php

declare(strict_types=1);

namespace Lou\Plugin\FormUploads;

use Lou\App;
use Lou\Db\Database;
use Lou\Settings;
use Lou\Support\Fs;

/**
 * Where uploaded form files live and how long: var/plugins/form-uploads/<submission id>/<32 random hex characters>, no
 * extension, outside the web root (and a deny-all .htaccess in case the document root is set one level too high).
 * The table submission_files knows each file's name, type, size and checksum. Settings (admins only, not
 * site/config.php): the storage quota, the bytes one visitor may send a day, and how many days files are kept.
 */
final class Files
{
    public const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS submission_files (
            id INTEGER PRIMARY KEY,
            submission_id INTEGER NOT NULL,
            field TEXT NOT NULL,
            name TEXT NOT NULL,
            stored TEXT NOT NULL,
            ext TEXT NOT NULL,
            bytes INTEGER NOT NULL,
            sha256 TEXT NOT NULL,
            width INTEGER,
            height INTEGER,
            created_at TEXT NOT NULL,
            deleted_at TEXT,
            deleted_why TEXT
        );
        CREATE INDEX IF NOT EXISTS submission_files_submission ON submission_files (submission_id);
        CREATE INDEX IF NOT EXISTS submission_files_created ON submission_files (created_at);
        SQL;

    public const DEFAULTS = ['quota_mb' => 500, 'visitor_mb' => 30, 'keep_days' => 90];
    private const TMP_MAX_AGE = 3600;

    public function __construct(public readonly App $app, public readonly Database $db)
    {
        $db->pdo->exec(self::SCHEMA);
    }

    public function dir(): string
    {
        return $this->app->varDir . '/plugins/form-uploads';
    }

    /** The folders, created on first use with the deny-all .htaccess. */
    public function ensureDir(string $sub = ''): string
    {
        $dir = $this->dir();
        if (!is_dir($dir)) {
            Fs::ensureDir($dir);
            @chmod($dir, 0700);
        }
        if (!is_file("$dir/.htaccess")) {
            Fs::write("$dir/.htaccess", "# Lou: form uploads are only downloaded through the admin\nRequire all denied\n");
        }
        if ($sub !== '' && !is_dir("$dir/$sub")) {
            Fs::ensureDir("$dir/$sub");
            @chmod("$dir/$sub", 0700);
        }
        return $sub === '' ? $dir : "$dir/$sub";
    }

    /** @return array{quota_mb: int, visitor_mb: int, keep_days: int} */
    public function settings(): array
    {
        $s = (array) (Settings::read($this->app)['plugins']['form-uploads']['settings'] ?? []);
        $out = self::DEFAULTS;
        foreach ($out as $k => $default) {
            if (isset($s[$k]) && is_numeric($s[$k])) {
                $out[$k] = max(0, (int) $s[$k]);
            }
        }
        return $out;
    }

    /** Days a form's files are kept: the form's 'keep_files_days', else the setting. 0 = until deleted. */
    public function keepDays(string $form): int
    {
        $def = $this->app->config['forms'][$form] ?? [];
        return is_array($def) && isset($def['keep_files_days']) ? max(0, (int) $def['keep_files_days']) : $this->settings()['keep_days'];
    }

    /** Bytes of the files kept now. */
    public function used(): int
    {
        return (int) $this->db->run('SELECT COALESCE(SUM(bytes), 0) FROM submission_files WHERE deleted_at IS NULL')->fetchColumn();
    }

    public function quota(): int
    {
        return $this->settings()['quota_mb'] * 1048576;
    }

    /** Bytes a visitor (by the hashed IP the submissions table keeps) sent since $since. */
    public function sentBy(string $ipHash, int $since): int
    {
        return (int) $this->db->run('SELECT COALESCE(SUM(f.bytes), 0) FROM submission_files f JOIN submissions s ON s.id = f.submission_id
            WHERE s.ip_hash = ? AND f.created_at >= ?', [$ipHash, gmdate('c', $since)])->fetchColumn();
    }

    /**
     * Keeps checked files for a submission. @param list<array{path: string, name: string, ext: string, bytes: int,
     * width?: int|null, height?: int|null, uploaded: bool}> $files @return list<array<string, mixed>> the rows written
     */
    public function save(int $submission, string $field, array $files, int $now): array
    {
        $dir = $this->ensureDir((string) $submission);
        $rows = [];
        foreach ($files as $f) {
            $stored = bin2hex(random_bytes(16));
            $dest = "$dir/$stored";
            $ok = $f['uploaded'] && PHP_SAPI !== 'cli' ? move_uploaded_file($f['path'], $dest) : @rename($f['path'], $dest);
            if (!$ok) {
                throw new \Lou\LouException('Saving an uploaded file failed');
            }
            @chmod($dest, 0600);
            $row = ['submission_id' => $submission, 'field' => $field, 'name' => $f['name'], 'stored' => $stored, 'ext' => $f['ext'],
                'bytes' => (int) filesize($dest), 'sha256' => (string) hash_file('sha256', $dest), 'width' => $f['width'] ?? null,
                'height' => $f['height'] ?? null, 'created_at' => gmdate('c', $now)];
            $this->db->run('INSERT INTO submission_files (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')',
                array_values($row));
            $rows[] = ['id' => (int) $this->db->pdo->lastInsertId()] + $row;
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function ofSubmission(int $submission): array
    {
        return $this->db->run('SELECT * FROM submission_files WHERE submission_id = ? ORDER BY id', [$submission])->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->run('SELECT * FROM submission_files WHERE id = ?', [$id])->fetch() ?: null;
    }

    /** The file on disk, or null when it was deleted or is gone (a host's malware scanner may quarantine one). */
    public function path(array $row): ?string
    {
        if ($row['deleted_at'] !== null || !preg_match('/^[0-9a-f]{32}$/', (string) $row['stored'])) {
            return null;
        }
        $file = $this->dir() . '/' . (int) $row['submission_id'] . '/' . $row['stored'];
        return is_file($file) ? $file : null;
    }

    /** Deletes the files of a deleted submission, and their rows. */
    public function deleteSubmission(int $submission): int
    {
        $rows = $this->ofSubmission($submission);
        foreach ($rows as $r) {
            if (preg_match('/^[0-9a-f]{32}$/', (string) $r['stored'])) {
                @unlink($this->dir() . "/$submission/" . $r['stored']);
            }
        }
        @rmdir($this->dir() . "/$submission");
        $this->db->run('DELETE FROM submission_files WHERE submission_id = ?', [$submission]);
        return count($rows);
    }

    /**
     * Deletes files past their form's keep time (the row stays, marked, so the submission says when its files went),
     * files of submissions that no longer exist, folders nothing knows and temp files older than an hour.
     * @return array{expired: int, orphans: int, bytes: int}
     */
    public function cleanup(int $now): array
    {
        $expired = 0;
        $bytes = 0;
        $rows = $this->db->run('SELECT f.id, f.submission_id, f.stored, f.bytes, f.created_at, s.form FROM submission_files f
            JOIN submissions s ON s.id = f.submission_id WHERE f.deleted_at IS NULL')->fetchAll();
        $keep = [];
        foreach ($rows as $r) {
            $days = $keep[$r['form']] ??= $this->keepDays((string) $r['form']);
            if ($days > 0 && strtotime((string) $r['created_at']) < $now - $days * 86400) {
                if (preg_match('/^[0-9a-f]{32}$/', (string) $r['stored'])) {
                    @unlink($this->dir() . '/' . (int) $r['submission_id'] . '/' . $r['stored']);
                    @rmdir($this->dir() . '/' . (int) $r['submission_id']);
                }
                $this->db->run("UPDATE submission_files SET deleted_at = ?, deleted_why = 'expired' WHERE id = ?", [gmdate('c', $now), $r['id']]);
                $expired++;
                $bytes += (int) $r['bytes'];
            }
        }
        $orphans = 0;
        foreach ($this->db->run('SELECT DISTINCT submission_id FROM submission_files WHERE submission_id NOT IN (SELECT id FROM submissions)')->fetchAll() as $o) {
            $orphans += $this->deleteSubmission((int) $o['submission_id']);
        }
        $dir = $this->dir();
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $entry) {
            if (preg_match('/^\d+$/', $entry) && is_dir("$dir/$entry")
                && !$this->db->run('SELECT 1 FROM submissions WHERE id = ?', [(int) $entry])->fetchColumn()) {
                Fs::removeDir("$dir/$entry");
            }
        }
        foreach (is_dir("$dir/.tmp") ? (scandir("$dir/.tmp") ?: []) : [] as $entry) {
            $file = "$dir/.tmp/$entry";
            if (is_file($file) && filemtime($file) < $now - self::TMP_MAX_AGE) {
                @unlink($file);
            }
        }
        if (is_dir($dir)) {
            @touch("$dir/.last-cleanup", $now);
        }
        return ['expired' => $expired, 'orphans' => $orphans, 'bytes' => $bytes];
    }

    /** When cleanup() last ran (0: never). */
    public function lastCleanup(): int
    {
        $f = $this->dir() . '/.last-cleanup';
        clearstatcache(true, $f);
        return is_file($f) ? (int) filemtime($f) : 0;
    }

    /** cleanup() at most once a day: on admin pages and now and then on a submit, so no cron job is needed. */
    public function cleanupIfDue(int $now): void
    {
        if ($this->lastCleanup() < $now - 86400) {
            $this->cleanup($now);
        }
    }
}
