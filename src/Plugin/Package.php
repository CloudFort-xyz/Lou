<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\LouException;
use Lou\Setup\Release;
use Lou\Support\Fs;

/**
 * Plugin zips: lou-plugin-<id>-<version>.zip, built by the release workflow (php lou release-plugins) and signed with
 * the same Ed25519 key as Lou's own releases.
 *
 *   <id>/plugin.json, Plugin.php, src/, public/, views/, lang/   the plugin
 *   <id>/release.json    name "lou-plugin", id, version, lou, and the SHA-256 of every file above
 *   <id>/release.sig     Ed25519 signature of release.json (missing in unsigned zips, which only local plugins may be)
 *
 * extract() checks the signature (when asked to), every file against release.json, and refuses anything outside <id>/.
 */
final class Package
{
    private const MAX_FILES = 2000;
    private const MAX_BYTES = 32 * 1024 * 1024;

    /** @return list<string> the files of a plugin folder that go into its zip (tests and dot files stay out) */
    public static function files(string $dir): array
    {
        return array_values(array_filter(Fs::files($dir), static fn (string $rel): bool =>
            !str_starts_with($rel, 'tests/') && !preg_match('#(^|/)\.#', $rel) && !in_array($rel, ['release.json', 'release.sig'], true)));
    }

    public static function fileName(string $id, string $version): string
    {
        return "lou-plugin-$id-$version.zip";
    }

    /** Builds the zip of the plugin in $dir into $outDir and returns its path. */
    public static function build(string $dir, string $outDir, ?string $secretKey = null): string
    {
        $m = Manifest::fromDir($dir, true);
        $files = [];
        foreach (self::files($dir) as $rel) {
            $files[$rel] = (string) file_get_contents("$dir/$rel");
        }
        ksort($files);
        $release = json_encode([
            'name' => 'lou-plugin', 'id' => $m->id, 'version' => $m->version, 'lou' => $m->lou, 'built' => gmdate('c'),
            'files' => array_map(static fn (string $c): string => hash('sha256', $c), $files),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        Fs::ensureDir($outDir);
        $file = rtrim($outDir, '/') . '/' . self::fileName($m->id, $m->version);
        @unlink($file);
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new LouException("Cannot create $file");
        }
        $add = static function (string $name, string $contents) use ($zip): void {
            $zip->addFromString($name, $contents);
            $zip->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, 0100644 << 16);
        };
        foreach ($files as $rel => $contents) {
            $add("$m->id/$rel", $contents);
        }
        $add("$m->id/release.json", $release);
        if ($secretKey !== null) {
            $add("$m->id/release.sig", Release::sign($release, $secretKey) . "\n");
        }
        if (!$zip->close()) {
            throw new LouException("Writing $file failed");
        }
        return $file;
    }

    /**
     * Unpacks a plugin zip into $into/<id>/ after checking it. Returns its release.json with 'signed' (whether a valid
     * signature from $publicKey was found) and the manifest.
     * @param string|null $publicKey the key official plugins are signed with (null: Lou's release key, if any)
     * @param bool $requireSignature refuse a zip without a valid signature
     * @return array{id: string, version: string, signed: bool, manifest: Manifest}
     */
    public static function extract(string $zipFile, string $into, ?string $publicKey, bool $requireSignature): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile, \ZipArchive::RDONLY) !== true) {
            throw new LouException('This is not a zip file');
        }
        try {
            $first = (string) ($zip->getNameIndex(0) ?: '');
            $id = explode('/', $first)[0];
            if (!preg_match(Manifest::ID, $id)) {
                throw new LouException('This is not a Lou plugin zip (it must hold one folder named after the plugin)');
            }
            $raw = $zip->getFromName("$id/release.json");
            $release = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($release) || ($release['name'] ?? '') !== 'lou-plugin' || ($release['id'] ?? '') !== $id || !is_array($release['files'] ?? null)) {
                throw new LouException("This is not a Lou plugin zip (no $id/release.json)");
            }
            $sig = $zip->getFromName("$id/release.sig");
            $signed = $publicKey !== null && is_string($sig) && trim($sig) !== '' && Release::verify((string) $raw, trim($sig), $publicKey);
            if ($requireSignature && !$signed) {
                throw new LouException(is_string($sig) && trim($sig) !== ''
                    ? 'The plugin\'s signature is not valid: the zip was changed or was not made by Lou'
                    : 'This plugin zip is not signed by Lou');
            }
            if ($zip->numFiles > self::MAX_FILES) {
                throw new LouException('The zip has too many files');
            }
            $seen = [];
            $total = 0;
            Fs::ensureDir("$into/$id");
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                if (str_ends_with($name, '/')) {
                    continue;
                }
                if (!str_starts_with($name, "$id/") || str_contains($name, '..') || str_contains($name, '\\') || str_contains($name, "\0")) {
                    throw new LouException("Unexpected file in the plugin zip: $name");
                }
                $rel = substr($name, strlen($id) + 1);
                if ($rel === 'release.json' || $rel === 'release.sig') {
                    Fs::write("$into/$id/$rel", (string) $zip->getFromIndex($i));
                    continue;
                }
                $want = $release['files'][$rel] ?? null;
                if (!is_string($want)) {
                    throw new LouException("File not listed in release.json: $rel");
                }
                $total += (int) ($stat['size'] ?? 0);
                if ($total > self::MAX_BYTES) {
                    throw new LouException('The plugin is too large');
                }
                $data = $zip->getFromIndex($i);
                if (!is_string($data) || !hash_equals($want, hash('sha256', $data))) {
                    throw new LouException("Checksum mismatch: $rel");
                }
                Fs::write("$into/$id/$rel", $data);
                $seen[$rel] = true;
            }
            foreach (array_keys($release['files']) as $rel) {
                if (!isset($seen[$rel])) {
                    throw new LouException("Missing from the zip: $rel");
                }
            }
            $m = Manifest::fromDir("$into/$id", true);
            if ($m->version !== ($release['version'] ?? null)) {
                throw new LouException('plugin.json and release.json disagree about the version');
            }
            return ['id' => $id, 'version' => $m->version, 'signed' => $signed, 'manifest' => $m];
        } catch (\Throwable $e) {
            Fs::removeDir("$into/$id");
            throw $e;
        } finally {
            $zip->close();
        }
    }
}
