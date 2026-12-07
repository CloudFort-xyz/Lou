<?php

declare(strict_types=1);

namespace Lou\Support;

/**
 * SHA-256 of files, remembered between requests in a small JSON file (var/cache/file-hashes.json), so asking
 * "did site/ change since the last build?" on every admin page doesn't read every upload each time.
 *
 * A hash is reused only while the file is the same file on disk with the same size and modification time
 * (device, inode, size, mtime). Lou never rewrites a file in place (Fs::write() and Fs::copyFile() make a new
 * file), so any change by Lou gives a new inode; a change by hand (FTP) changes the modification time.
 */
final class FileHashes
{
    /** @var array<string, string> */
    private array $cache;
    /** @var array<string, true> */
    private array $used = [];
    private bool $dirty = false;

    public function __construct(private readonly string $file)
    {
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $this->cache = is_array($data) ? array_filter($data, 'is_string') : [];
    }

    public function hash(string $path): string
    {
        $st = @stat($path);
        if ($st === false || $st['ino'] === 0) {
            return (string) hash_file('sha256', $path);   // no inode numbers (some Windows setups): nothing to key on
        }
                // not ctime: hard-linking the file into a draft or a build changes it, and would forget the hash each time
        $key = "{$st['dev']}:{$st['ino']}:{$st['size']}:{$st['mtime']}";
        $this->used[$key] = true;
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = (string) hash_file('sha256', $path);
            $this->dirty = true;
        }
        return $this->cache[$key];
    }

    /**
     * Write the cache down when it learned something. Entries of files that are gone are dropped once they
     * outnumber the ones asked about this time (drafts and previews share most files with the site, so they
     * are asked about too).
     */
    public function save(): void
    {
        $prune = count($this->cache) > 3 * count($this->used) + 1000;
        if (!$this->dirty && !$prune) {
            return;
        }
        try {
            Fs::writeJson($this->file, $prune ? array_intersect_key($this->cache, $this->used) : $this->cache);
        } catch (\Lou\LouException) {
            // only a cache: the next request hashes again
        }
    }
}
