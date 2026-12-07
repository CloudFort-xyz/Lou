<?php

declare(strict_types=1);

namespace Lou\Backup;

use Lou\App;
use Lou\Bridge\PathPolicy;
use Lou\Content\Workspace;
use Lou\LouException;
use Lou\Support\Fs;
use Lou\Support\Str;

/**
 * Single-file backups: one .zip with site/, a SQLite snapshot and a manifest.
 *
 * A backup holds the PARTS chosen when it was made (all but the edit history by default), and the manifest lists
 * them. Restoring replaces only the parts the backup holds and that were asked for; everything else stays as it is.
 * Backups made before parts existed hold content, media, design and (when it was there) the database.
 *
 * File names are stored as UTF-8 (ZipArchive sets the UTF-8 flag), contents are binary-safe.
 * Secrets (.env.php) are only included when a password is given, and then every entry is AES-256 encrypted.
 */
final class Backup
{
    public const FORMAT = 1;

    /** Every part a backup can hold, in display order. content, media and design split site/ between them. */
    public const PARTS = ['content', 'media', 'design', 'database', 'history', 'themes'];

    /** Left out unless asked for: it only matters for undoing old changes and can grow large. */
    public const OPTIONAL = ['history'];

    /** Parts that live in var/<name>/ and are stored as <name>/ in the zip. */
    private const VAR_PARTS = ['history', 'themes'];

    /** The parts to back up when none are chosen. */
    public static function defaultParts(): array
    {
        return array_values(array_diff(self::PARTS, self::OPTIONAL));
    }

    /** Which part a file in site/ belongs to. */
    public static function partOf(string $rel): string
    {
        return match (true) {
            str_starts_with($rel, 'assets/uploads/'), $rel === 'media.json'          => 'media',
            str_starts_with($rel, 'templates/') || str_starts_with($rel, 'assets/'),
            $rel === \Lou\Build\CustomCss::FILE                                  => 'design',
            default                                                                  => 'content',
        };
    }

    /**
     * @param list<string>|null $parts
     * @return list<string> the known parts among $parts, in PARTS order (the defaults for null)
     */
    public static function parts(?array $parts): array
    {
        if ($parts === null) {
            return self::defaultParts();
        }
        $unknown = array_diff($parts, self::PARTS);
        if ($unknown) {
            throw new LouException('Unknown backup part: ' . implode(', ', $unknown) . ' (known: ' . implode(', ', self::PARTS) . ')');
        }
        return array_values(array_intersect(self::PARTS, $parts));
    }

    /**
     * The parts a backup holds, from its manifest.
     * @param array<string, mixed> $manifest
     * @return list<string>
     */
    public static function partsOf(array $manifest): array
    {
        if (isset($manifest['parts']) && is_array($manifest['parts'])) {
            return array_values(array_intersect(self::PARTS, $manifest['parts']));
        }
        return isset($manifest['files']['lou.sqlite']) ? ['content', 'media', 'design', 'database'] : ['content', 'media', 'design'];
    }

    /**
     * Bytes each part would add to a backup now (before compression). Parts that don't apply here are left out:
     * the database before anything was saved, edit history before the first publish, stored themes when none.
     * @return array<string, int>
     */
    public function sizes(): array
    {
        $sizes = array_fill_keys(['content', 'media', 'design'], 0);
        foreach (Fs::files($this->app->siteDir) as $rel) {
            $sizes[self::partOf($rel)] += (int) filesize($this->app->siteDir . '/' . $rel);
        }
        if (is_file($this->app->databaseFile())) {
            $sizes['database'] = (int) filesize($this->app->databaseFile());
        }
        foreach (self::VAR_PARTS as $part) {
            $dir = $this->app->varDir . '/' . $part;
            if (is_dir($dir)) {
                $sizes[$part] = 0;
                foreach (Fs::files($dir) as $rel) {
                    $sizes[$part] += (int) filesize("$dir/$rel");
                }
            }
        }
        return array_intersect_key(array_replace(array_flip(self::PARTS), $sizes), $sizes);
    }

    /**
     * The manifest of a backup file, or null when it isn't a readable Lou backup. Cheap: reads one entry.
     * @return array<string, mixed>|null
     */
    public static function manifest(string $file): ?array
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        $m = json_decode((string) $zip->getFromName('manifest.json'), true);
        $zip->close();
        return is_array($m) ? $m : null;
    }

    public function __construct(private readonly App $app)
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new LouException('The PHP zip extension is required for backups');
        }
    }

    public function backupDir(): string
    {
        return $this->app->varDir . '/backups';
    }

    /**
     * @param list<string>|null $parts what to include (see PARTS); null = the defaults
     * @return string path of the created backup
     */
    public function create(?string $file = null, ?string $password = null, ?int $keep = null, ?array $parts = null): string
    {
        $parts = self::parts($parts);
        if ($parts === []) {
            throw new LouException('Choose at least one part to back up');
        }
        // Edit history and stored themes count as held only when there are some, so restoring the backup on
        // another install never wipes that install's own.
        $parts = array_values(array_filter($parts, fn ($p) => !in_array($p, self::VAR_PARTS, true) || is_dir($this->app->varDir . "/$p")));
        if ($parts === []) {
            throw new LouException('There is nothing to back up in the parts you chose.');
        }
        $slug = Str::slug((string) $this->app->config['name'], 'site');
        $file ??= $this->backupDir() . '/lou-backup-' . $slug . '-' . gmdate('Ymd-His') . '.zip';
        Fs::ensureDir(dirname($file));

        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new LouException("Cannot create backup file: $file");
        }

        $checksums = [];
        foreach (Fs::files($this->app->siteDir) as $rel) {
            if (!in_array(self::partOf($rel), $parts, true)) {
                continue;
            }
            $path = $this->app->siteDir . '/' . $rel;
            $zip->addFile($path, 'site/' . $rel);
            $checksums['site/' . $rel] = hash_file('sha256', $path);
        }
        foreach (array_intersect(self::VAR_PARTS, $parts) as $part) {
            $dir = $this->app->varDir . '/' . $part;
            foreach (Fs::files($dir) as $rel) {
                $zip->addFile("$dir/$rel", "$part/$rel");
                $checksums["$part/$rel"] = hash_file('sha256', "$dir/$rel");
            }
        }

        $snapshot = null;
        if (in_array('database', $parts, true) && is_file($this->app->databaseFile())) {
            $snapshot = $this->app->varDir . '/.backup-' . bin2hex(random_bytes(4)) . '.sqlite';
            $pdo = new \PDO('sqlite:' . $this->app->databaseFile());
            $pdo->exec('VACUUM INTO ' . $pdo->quote($snapshot));
            $pdo = null;
            $zip->addFile($snapshot, 'lou.sqlite');
            $checksums['lou.sqlite'] = hash_file('sha256', $snapshot);
        }

        if ($password !== null && is_file($this->app->envFile())) {
            $zip->addFile($this->app->envFile(), '.env.php');
            $checksums['.env.php'] = hash_file('sha256', $this->app->envFile());
        }

        $manifest = [
            'format'    => self::FORMAT,
            'lou'       => App::VERSION,
            'created'   => gmdate('c'),
            'site'      => $this->app->config['name'],
            'languages' => $this->app->config['languages'],
            'encrypted' => $password !== null,
            'parts'     => $parts,
            'files'     => $checksums,
        ];
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        if ($password !== null) {
            $zip->setPassword($password);
            foreach (array_keys($checksums) as $name) {
                $zip->setEncryptionName($name, \ZipArchive::EM_AES_256, $password);
            }
        }
        $ok = $zip->close();
        if ($snapshot !== null) {
            @unlink($snapshot);
        }
        if (!$ok) {
            throw new LouException("Writing the backup failed: $file");
        }

        if ($keep !== null) {
            $this->prune($keep);
        }
        return $file;
    }

    /**
     * Restore a backup over site/ (the CLI's restore). Only the parts in $only that the backup holds are replaced,
     * the rest stays as it is. The current state is backed up first. Returns the path of that safety backup.
     *
     * (When the admin exists, restores go to staging for preview + approval first.)
     *
     * @param list<string>|null $only parts to restore; null = everything the backup holds
     */
    public function restore(string $file, ?string $password = null, ?array $only = null): string
    {
        $tmp = $this->app->varDir . '/.restore-' . bin2hex(random_bytes(4));
        $manifest = $this->extractAndVerify($file, $password, $tmp);

        try {
            $parts = $this->restoring($manifest, $only);
            $this->assembleSite($tmp, $parts);
            $safety = $this->safetyBackup($parts);

            $old = $this->app->siteDir . '.old-' . bin2hex(random_bytes(3));
            if (is_dir($this->app->siteDir) && !rename($this->app->siteDir, $old)) {
                throw new LouException('Cannot move the current site/ out of the way');
            }
            if (!rename("$tmp/site", $this->app->siteDir)) {
                rename($old, $this->app->siteDir);
                throw new LouException('Cannot move the restored site/ into place');
            }
            Fs::removeDir($old);
            $this->restoreOutsideSite($tmp, $parts);
            // the restored content defines the new baseline for redirect detection
            @unlink($this->app->varDir . '/manifest.json');
            return $safety;
        } finally {
            Fs::removeDir($tmp);
        }
    }

    /**
     * The admin's restore: the backup's site/ goes onto staging, so it is previewed and published through Review
     * like any other change (the CLI's restore() replaces site/ directly). A backup is a zip anyone could have
     * made, so its templates and config.php get the same checks as an assistant's, and it may not contain
     * dotfiles (an assets/.htaccess would be copied into the web root) or PHP outside templates/ and config.php.
     * Parts of the site the backup doesn't hold (or that aren't in $only) are taken from the live site.
     * The database, edit history and stored themes, which are not part of the site, are restored right away.
     *
     * @param list<string>|null $only parts to restore; null = everything the backup holds
     * @return array{safety: string, files: list<string>, parts: list<string>} the safety backup, the files that
     *         differ from the live site, and the parts that were restored
     */
    public function restoreToStaging(string $file, ?string $password, ?array $only, Workspace $staging): array
    {
        $tmp = $this->app->varDir . '/.restore-' . bin2hex(random_bytes(4));
        $manifest = $this->extractAndVerify($file, $password, $tmp);
        try {
            $parts = $this->restoring($manifest, $only);
            $site = array_intersect(['content', 'media', 'design'], $parts) !== [];
            if ($site && $staging->exists()) {
                throw new LouException('Something is waiting on Review. Publish or reject it first, then restore the backup.');
            }
            $this->assembleSite($tmp, $parts, true);
            $safety = $this->safetyBackup($parts);
            if (!$site) {
                $this->restoreOutsideSite($tmp, $parts);
                return ['safety' => $safety, 'files' => [], 'parts' => $parts];
            }
            $staging->open();
            Fs::removeDir($staging->siteDir());
            if (!rename("$tmp/site", $staging->siteDir())) {
                $staging->discard();
                throw new LouException('Cannot move the restored site onto staging');
            }
            $staging->touch();
            $files = $staging->changedFiles();
            if ($files === []) {
                $staging->discard();
            }
            $this->restoreOutsideSite($tmp, $parts);
            return ['safety' => $safety, 'files' => $files, 'parts' => $parts];
        } finally {
            Fs::removeDir($tmp);
        }
    }

    /**
     * @param array<string, mixed> $manifest
     * @param list<string>|null    $only
     * @return list<string> the parts to restore: those the backup holds, narrowed to $only
     */
    private function restoring(array $manifest, ?array $only): array
    {
        $held = self::partsOf($manifest);
        $parts = $only === null ? $held : array_values(array_intersect($held, self::parts($only)));
        if ($parts === []) {
            throw new LouException('This backup holds none of the parts you chose to restore.');
        }
        return $parts;
    }

    /** Before a restore: everything it may replace, plus the usual parts. */
    private function safetyBackup(array $parts): string
    {
        return $this->create($this->backupDir() . '/before-restore-' . gmdate('Ymd-His') . '.zip', null, null, array_merge(self::defaultParts(), $parts));
    }

    /**
     * Turn the extracted $tmp/site into the complete site to restore: files of parts not being restored are
     * dropped, and the live site's files of those parts are copied in. With $check, what comes from the backup
     * (and the edit history and themes it brings) must pass the upload checks first.
     */
    private function assembleSite(string $tmp, array $parts, bool $check = false): void
    {
        $dir = "$tmp/site";
        Fs::ensureDir($dir);
        foreach (Fs::files($dir) as $rel) {
            if (!in_array(self::partOf($rel), $parts, true)) {
                unlink("$dir/$rel");
            }
        }
        if ($check) {
            $problems = self::check($dir);
            foreach (array_intersect(self::VAR_PARTS, $parts) as $part) {
                array_push($problems, ...self::checkStored("$tmp/$part", $part));
            }
            if ($problems) {
                throw new LouException('This backup was not restored, because it contains files Lou does not accept:', $problems);
            }
        }
        foreach (Fs::files($this->app->siteDir) as $rel) {
            if (!in_array(self::partOf($rel), $parts, true)) {
                Fs::ensureDir(dirname("$dir/$rel"));
                copy($this->app->siteDir . "/$rel", "$dir/$rel");
            }
        }
    }

    /** Put the database, edit history and stored themes from the backup in place (those of $parts it holds). */
    private function restoreOutsideSite(string $tmp, array $parts): void
    {
        Fs::ensureDir($this->app->varDir);
        if (in_array('database', $parts, true) && is_file("$tmp/lou.sqlite")) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($this->app->databaseFile() . $suffix);
            }
            rename("$tmp/lou.sqlite", $this->app->databaseFile());
            // A restored database may hold assistant sign-ins that nobody approved on this install: drop them,
            // assistants connect again. (Site files are reviewed before they go live; the database is not.)
            $db = new \Lou\Db\Database($this->app->databaseFile());
            foreach (['oauth_tokens', 'oauth_codes', 'oauth_grants'] as $table) {
                $db->run("DELETE FROM $table");
            }
            $db->audit('backup', 'restore-revoked-oauth', 'assistant sign-ins from the backup were removed');
        }
        foreach (array_intersect(self::VAR_PARTS, $parts) as $part) {
            Fs::removeDir($this->app->varDir . '/' . $part);
            if (is_dir("$tmp/$part")) {
                rename("$tmp/$part", $this->app->varDir . '/' . $part);
            }
        }
    }

    /**
     * Edit history and stored themes hold copies of site files: the same rules apply to them (no dotfiles, and
     * PHP must pass the template checks), since a rollback or a theme switch can bring them back into the site.
     * @return list<string>
     */
    private static function checkStored(string $dir, string $part): array
    {
        $problems = [];
        foreach (Fs::files($dir) as $rel) {
            if (preg_match('#(^|/)\.#', $rel)) {
                $problems[] = "$part/$rel: hidden files (starting with a dot) are not allowed";
            } elseif (PathPolicy::isExecutableName($rel) && !str_ends_with($rel, '.php')) {
                $problems[] = "$part/$rel: script files other than templates are not allowed";
            } elseif (str_ends_with(strtolower($rel), '.php')) {
                $as = basename($rel) === 'config.php' ? 'config.php' : 'templates/' . basename($rel);
                foreach (PathPolicy::checkContent($as, (string) file_get_contents("$dir/$rel")) as $p) {
                    $problems[] = "$part/$rel: $p";
                }
            }
        }
        return $problems;
    }

    /** @return list<string> what an uploaded site may not contain */
    private static function check(string $siteDir): array
    {
        $problems = [];
        foreach (Fs::files($siteDir) as $rel) {
            if (preg_match('#(^|/)\.#', $rel)) {
                $problems[] = "$rel: hidden files (starting with a dot) are not allowed";
            } elseif (PathPolicy::isExecutableName($rel) && !((str_starts_with($rel, 'templates/') || $rel === 'config.php') && str_ends_with($rel, '.php'))) {
                $problems[] = "$rel: PHP files may only be in templates/ or be config.php";
            } elseif (str_starts_with($rel, 'templates/') || $rel === 'config.php' || $rel === \Lou\Build\CustomCode::FILE) {
                array_push($problems, ...PathPolicy::checkContent($rel, (string) file_get_contents("$siteDir/$rel")));
            }
        }
        return $problems;
    }

    /** @return array<string, mixed> the manifest */
    public function extractAndVerify(string $file, ?string $password, string $into): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw new LouException("Cannot open backup: $file");
        }
        try {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT) {
                throw new LouException('Not a Lou backup (missing or unknown manifest.json)');
            }
            if (!empty($manifest['encrypted'])) {
                if ($password === null) {
                    throw new LouException('This backup is encrypted: a password is required');
                }
                $zip->setPassword($password);
            }
            $errors = [];
            Fs::ensureDir($into);
            foreach ($manifest['files'] as $name => $sha) {
                if (str_contains($name, '..') || str_starts_with($name, '/')
                    || !preg_match('#^(site|history|themes)/.|^(lou\.sqlite|\.env\.php)$#', $name)) {
                    throw new LouException("Unsafe path in backup: $name");
                }
                $data = $zip->getFromName($name);
                if ($data === false) {
                    $errors[] = "Missing or unreadable: $name" . (!empty($manifest['encrypted']) ? ' (wrong password?)' : '');
                    continue;
                }
                if (hash('sha256', $data) !== $sha) {
                    $errors[] = "Checksum mismatch: $name";
                    continue;
                }
                Fs::write("$into/$name", $data);
            }
            if ($errors) {
                Fs::removeDir($into);
                throw new LouException('Backup verification failed:', $errors);
            }
            if (in_array('content', self::partsOf($manifest), true) && !is_dir("$into/site")) {
                Fs::removeDir($into);
                throw new LouException('Backup contains no site/ directory');
            }
            return $manifest;
        } finally {
            $zip->close();
        }
    }

    public function prune(int $keep): void
    {
        $all = glob($this->backupDir() . '/lou-backup-*.zip') ?: [];
        sort($all);
        foreach (array_slice($all, 0, max(0, count($all) - max(1, $keep))) as $f) {
            unlink($f);
        }
    }

    /**
     * Every backup in var/backups/, newest first. created: from the name's -YYYYMMDD-HHMMSS (UTC), else the file time.
     * @return list<array{file: string, created: int, size: int}>
     */
    public function all(): array
    {
        $list = [];
        foreach (glob($this->backupDir() . '/*.zip') ?: [] as $path) {
            $file = basename($path);
            if (!self::validName($file)) {
                continue;
            }
            $at = preg_match('/-(\d{8}-\d{6})\.zip$/', $file, $m)
                ? \DateTimeImmutable::createFromFormat('!Ymd-His', $m[1], new \DateTimeZone('UTC')) : false;
            $list[] = ['file' => $file, 'created' => $at ? $at->getTimestamp() : (int) filemtime($path), 'size' => (int) filesize($path)];
        }
        usort($list, static fn ($a, $b) => [$b['created'], $b['file']] <=> [$a['created'], $a['file']]);
        return $list;
    }

    /**
     * The backups a clean up would delete, newest first. With both rules, a backup goes only when it matches both:
     * made before $before AND not among the newest $keep.
     * @param int|null $before Unix time: backups made earlier than this
     * @param int|null $keep   how many of the newest backups to keep (at least 1)
     * @return list<array{file: string, created: int, size: int}>
     */
    public function cleanupCandidates(?int $before, ?int $keep): array
    {
        if ($before === null && $keep === null) {
            throw new LouException('Choose which backups to delete: made before a date, or all but the newest few.');
        }
        if ($keep !== null && $keep < 1) {
            throw new LouException('Keep at least one backup.');
        }
        $list = $this->all();
        if ($keep !== null) {
            $list = array_slice($list, $keep);
        }
        if ($before !== null) {
            $list = array_values(array_filter($list, static fn ($b) => $b['created'] < $before));
        }
        return $list;
    }

    /** Delete one backup by file name. False when there is no such backup (or the name tries to leave var/backups). */
    public function delete(string $file): bool
    {
        $path = $this->backupDir() . '/' . $file;
        if (!self::validName($file) || !is_file($path)) {
            return false;
        }
        if (!unlink($path)) {
            throw new LouException('Could not delete {file}. Check the file permissions of var/backups.', vars: ['file' => $file]);
        }
        return true;
    }

    /** A plain backup file name: no folders, ends in .zip. */
    public static function validName(string $file): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9._-]*\.zip$/i', $file);
    }
}
