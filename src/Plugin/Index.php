<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\App;
use Lou\Http\HttpClient;
use Lou\LouException;
use Lou\Setup\Release;
use Lou\Support\Fs;

/**
 * The official plugin index: plugins.json and plugins.json.sig on the repository's rolling "plugins" GitHub release,
 * regenerated and signed (same key as Lou's releases) by the release workflow whenever a plugin's version changes.
 *
 *   {"generated": "2026-12-10T18:00:00+00:00", "plugins": {"forms": {"name": "Forms", "summary": "…", "exposes": {…},
 *     "versions": [{"version": "1.0.0", "lou": ">=0.11 <1.0", "sha256": "…", "url": "https://github.com/…/lou-plugin-forms-1.0.0.zip"}]}}}
 *
 * An install remembers the newest "generated" it has seen (var/plugin-index.json) and refuses an older index, so an old,
 * genuinely signed index can't be replayed to offer a version with a known hole.
 */
final class Index
{
    public const RELEASE_TAG = 'plugins';
    private const MAX_INDEX = 2 * 1024 * 1024;
    private const MAX_ZIP = 32 * 1024 * 1024;

    /** @param list<string> $repos trusted repositories, the first is asked */
    public function __construct(
        private readonly App $app,
        private readonly HttpClient $http,
        private readonly array $repos,
        private readonly ?string $publicKey = null,
    ) {
    }

    private function key(): ?string
    {
        return $this->publicKey ?? Release::trustedKey();
    }

    public function url(string $file): string
    {
        return "https://github.com/{$this->repos[0]}/releases/download/" . self::RELEASE_TAG . "/$file";
    }

    private function cacheFile(): string
    {
        return $this->app->varDir . '/plugin-index.json';
    }

    /** Downloads, checks and keeps the index. @return array<string, mixed> */
    public function fetch(): array
    {
        $res = $this->http->request('GET', $this->url('plugins.json'), ['Accept' => 'application/json']);
        $sig = $this->http->request('GET', $this->url('plugins.json.sig'));
        if ($res['status'] !== 200 || $res['body'] === '' || strlen($res['body']) > self::MAX_INDEX) {
            throw new LouException("Could not load the plugin list (HTTP {$res['status']})");
        }
        $index = self::verify($res['body'], $sig['status'] === 200 ? trim($sig['body']) : '', $this->key());
        $seen = $this->cached();
        if ($seen !== null && strcmp((string) $index['generated'], (string) $seen['generated']) < 0) {
            throw new LouException('The plugin list is older than one this site has already seen, so it was not used');
        }
        Fs::writeJson($this->cacheFile(), $index + ['fetched_at' => gmdate('c')]);
        return $index;
    }

    /** The last index fetched, or null. @return array<string, mixed>|null */
    public function cached(): ?array
    {
        $file = $this->cacheFile();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) && is_array($data['plugins'] ?? null) ? $data : null;
    }

    /**
     * Checks an index's signature and shape. Without a key (a checkout with no release-key.pub) nothing is signed.
     * @return array<string, mixed>
     */
    public static function verify(string $json, string $signature, ?string $publicKey): array
    {
        if ($publicKey === null || $signature === '' || !Release::verify($json, $signature, $publicKey)) {
            throw new LouException('The plugin list is not signed by Lou');
        }
        $index = json_decode($json, true);
        if (!is_array($index) || !is_string($index['generated'] ?? null) || !is_array($index['plugins'] ?? null)) {
            throw new LouException('The plugin list is damaged');
        }
        return $index;
    }

    /**
     * The newest version of a plugin that fits this Lou version, or null.
     * @param array<string, mixed> $index
     * @return array{version: string, lou: string, sha256: string, url: string}|null
     */
    public static function best(array $index, string $id, string $louVersion = App::VERSION): ?array
    {
        $best = null;
        foreach ((array) ($index['plugins'][$id]['versions'] ?? []) as $v) {
            if (!is_array($v) || !is_string($v['version'] ?? null) || !Constraint::matches((string) ($v['lou'] ?? ''), $louVersion)) {
                continue;
            }
            if ($best === null || version_compare($v['version'], $best['version'], '>')) {
                $best = $v;
            }
        }
        return $best;
    }

    /** Downloads a plugin version from the index into var/ and checks its checksum. Returns the zip's path. */
    public function download(array $version): string
    {
        $url = (string) ($version['url'] ?? '');
        $ok = false;
        foreach ($this->repos as $repo) {
            $ok = $ok || str_starts_with($url, "https://github.com/$repo/releases/download/");
        }
        if (!$ok) {
            throw new LouException('The plugin list points somewhere Lou does not download from');
        }
        $res = $this->http->request('GET', $url, ['Accept' => 'application/octet-stream']);
        if ($res['status'] !== 200 || $res['body'] === '' || strlen($res['body']) > self::MAX_ZIP) {
            throw new LouException("Downloading the plugin failed (HTTP {$res['status']})");
        }
        if (!hash_equals((string) ($version['sha256'] ?? ''), hash('sha256', $res['body']))) {
            throw new LouException('The downloaded plugin does not match the plugin list');
        }
        $file = $this->app->varDir . '/updates/' . basename(parse_url($url, PHP_URL_PATH) ?: 'plugin.zip');
        Fs::write($file, $res['body']);
        return $file;
    }

    /**
     * Builds a signed index from plugin zips, merged into an older index (versions already listed are kept).
     * @param list<string> $zips
     * @param array<string, mixed>|null $old
     * @return array{json: string, sig: ?string}
     */
    public static function build(array $zips, ?array $old, string $baseUrl, ?string $secretKey): array
    {
        $plugins = (array) ($old['plugins'] ?? []);
        foreach ($zips as $zip) {
            $scratch = sys_get_temp_dir() . '/lou-index-' . bin2hex(random_bytes(4));
            try {
                $r = Package::extract($zip, $scratch, null, false);
            } finally {
                Fs::removeDir($scratch);
            }
            $m = $r['manifest'];
            $versions = array_values(array_filter((array) ($plugins[$m->id]['versions'] ?? []), fn ($v): bool => is_array($v) && ($v['version'] ?? '') !== $m->version));
            $versions[] = ['version' => $m->version, 'lou' => $m->lou, 'sha256' => hash_file('sha256', $zip), 'url' => rtrim($baseUrl, '/') . '/' . basename($zip)];
            usort($versions, fn (array $a, array $b): int => version_compare($b['version'], $a['version']));
            $plugins[$m->id] = ['name' => $m->name, 'summary' => $m->summary, 'requires' => $m->requires, 'exposes' => $m->exposes, 'versions' => $versions];
        }
        ksort($plugins);
        $json = json_encode(['generated' => gmdate('c'), 'plugins' => $plugins], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        return ['json' => $json, 'sig' => $secretKey !== null ? Release::sign($json, $secretKey) . "\n" : null];
    }
}
