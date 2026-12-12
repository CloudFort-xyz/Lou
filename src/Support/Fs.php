<?php

declare(strict_types=1);

namespace Lou\Support;

use Lou\LouException;

final class Fs
{
    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new LouException("Cannot create directory: $dir");
        }
    }

    /**
     * Write a file in one step: the contents go to a temp file next to it, which then replaces the file. Someone
     * reading it at the same moment (another request, a build) gets the old or the new version, never half of one,
     * and a full disk leaves the old file as it was. An existing file keeps its permissions (e.g. 0600).
     */
    public static function write(string $file, string $contents): void
    {
        $dir = dirname($file);
        self::ensureDir($dir);
        $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $contents) !== strlen($contents)) {
            @unlink($tmp);
            throw new LouException("Cannot write file: $file");
        }
        $mode = is_file($file) ? @fileperms($file) : false;
        if ($mode !== false) {
            @chmod($tmp, $mode & 0777);
        }
        if (!self::replace($tmp, $file)) {
            @unlink($tmp);
            throw new LouException("Cannot write file: $file");
        }
    }

    /** rename() over an existing file; on Windows a reader holding the file open can make it fail for a moment. */
    private static function replace(string $from, string $to): bool
    {
        for ($try = 0; ; $try++) {
            if (@rename($from, $to)) {
                return true;
            }
            if (PHP_OS_FAMILY !== 'Windows' || $try >= 4) {
                return false;
            }
            usleep(20000);
        }
    }

    public static function readJson(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            throw new LouException("Invalid JSON in $file: " . json_last_error_msg());
        }
        return $data;
    }

    public static function writeJson(string $file, array $data): void
    {
        self::write($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /**
     * Recursively copy $from into $to (merging into existing dirs).
     * $link: hard-link the files instead where the file system allows it (see copyFile()).
     */
    public static function copyDir(string $from, string $to, bool $link = false): void
    {
        self::ensureDir($to);
        foreach (self::files($from) as $rel) {
            self::copyFile("$from/$rel", "$to/$rel", $link);
        }
    }

    /**
     * Copy one file. An existing $to is replaced by a new file (temp file + rename), never overwritten in place,
     * so when $to was a hard link the other names of that file keep their contents.
     *
     * $link: make $to a hard link to $from instead of a copy, when the file system allows it (same disk, link()
     * not disabled); otherwise copy. Drafts, previews and builds link the files they don't change, so a site with
     * many large uploads isn't copied for each of them. That is only safe because nothing in Lou writes into an
     * existing file in place: Fs::write(), this method and the image and upload code all replace the file.
     */
    public static function copyFile(string $from, string $to, bool $link = false): void
    {
        $dir = dirname($to);
        self::ensureDir($dir);
        if (!file_exists($to)) {
            if (($link && self::link($from, $to)) || @copy($from, $to)) {
                return;
            }
            throw new LouException("Cannot copy $from");
        }
        if ($link && self::sameFile($from, $to)) {
            return; // already a link to it (and rename() would do nothing)
        }
        $tmp = $dir . '/.' . basename($to) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (!(($link && self::link($from, $tmp)) || @copy($from, $tmp)) || !self::replace($tmp, $to)) {
            @unlink($tmp);
            throw new LouException("Cannot copy $from");
        }
    }

    /** A temp file of write()/copyFile() (being written right now, or left by a crash): never part of a tree. */
    public static function isTemp(string $name): bool
    {
        return (bool) preg_match('/^\..+\.[0-9a-f]{8}\.tmp$/', $name);
    }

    /** Whether two paths are the same file on disk (hard links of each other, or the same path). */
    public static function sameFile(string $a, string $b): bool
    {
        $x = @stat($a);
        $y = @stat($b);
        return $x !== false && $y !== false && $x['ino'] !== 0 && $x['ino'] === $y['ino'] && $x['dev'] === $y['dev'];
    }

    /**
     * Whether PHP may look at $path under open_basedir (shared hosts often set it), so a check outside the allowed
     * folders can be skipped instead of logging a warning. $basedir defaults to the ini value; empty allows all.
     * Mirrors PHP's own rule: each entry is a plain prefix of the path, "." being the working folder.
     */
    public static function reachable(string $path, ?string $basedir = null): bool
    {
        $basedir ??= (string) ini_get('open_basedir');
        if ($basedir === '') {
            return true;
        }
        foreach (explode(PATH_SEPARATOR, $basedir) as $dir) {
            if ($dir === '.') {
                $dir = (string) getcwd();
            }
            if ($dir !== '' && str_starts_with($path, $dir)) {
                return true;
            }
        }
        return false;
    }

    private static function link(string $from, string $to): bool
    {
        return function_exists('link') && @link($from, $to);
    }

    /**
     * Move a file someone just made (a temp file, an upload) to $to, replacing what is there in one step.
     */
    public static function moveInto(string $from, string $to): void
    {
        self::ensureDir(dirname($to));
        if (!self::replace($from, $to)) {
            // another file system: copy next to $to first, so $to is still replaced in one step
            self::copyFile($from, $to);
            @unlink($from);
        }
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    /**
     * All files under $dir as sorted relative paths (dotfiles included).
     * @return list<string>
     */
    public static function files(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && !self::isTemp($f->getFilename())) {
                $out[] = substr($f->getPathname(), strlen($dir) + 1);
            }
        }
        sort($out);
        return $out;
    }
}
