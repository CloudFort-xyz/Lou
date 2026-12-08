<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\App;
use Lou\Content\Seo;
use Lou\Content\Site;
use Lou\Http\CurlHttpClient;
use Lou\Http\HttpClient;
use Lou\Support\Fs;

/**
 * IndexNow (https://www.indexnow.org): tells Bing, Yandex, Seznam, Naver and the other participating search
 * engines which addresses changed, right after a live build. Opt-in, set by an admin under Settings → Search
 * engines (var/settings.json "indexnow": {"enabled": true, "key": "…"}). Google doesn't take part.
 *
 * Live builds write the key file (/<key>.txt) and queue the addresses of new, changed, moved and removed pages.
 * The queue is sent in one POST to the shared endpoint and kept when sending fails, so the next build retries.
 * A failure never fails the build. The last result is kept in var/indexnow.json for the Settings page.
 */
final class IndexNow
{
    public const ENDPOINT = 'https://api.indexnow.org/indexnow';
    public const MAX_URLS = 10000;   // per request, from the protocol
    private const KEY_RE = '/^[a-f0-9]{32}$/';

    public function __construct(private readonly App $app, private readonly ?HttpClient $http = null)
    {
    }

    public static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** @return array{enabled: bool, key: string} */
    public function settings(): array
    {
        $s = (array) ($this->app->settings()['indexnow'] ?? []);
        $key = (string) ($s['key'] ?? '');
        return ['enabled' => !empty($s['enabled']) && preg_match(self::KEY_RE, $key) === 1, 'key' => $key];
    }

    public function enabled(): bool
    {
        return $this->settings()['enabled'];
    }

    public function keyFileName(): string
    {
        return $this->settings()['key'] . '.txt';
    }

    public function keyLocation(): string
    {
        return rtrim((string) $this->app->config['base_url'], '/') . '/' . $this->keyFileName();
    }

    /** @param list<string> $urls absolute addresses on this site */
    public function queue(array $urls): void
    {
        if ($urls === []) {
            return;
        }
        $file = $this->queueFile();
        $old = is_file($file) ? Fs::readJson($file) : [];
        $all = array_values(array_unique([...$old, ...$urls]));
        Fs::writeJson($file, array_slice($all, -self::MAX_URLS));
    }

    /** @return list<string> */
    public function queued(): array
    {
        return is_file($this->queueFile()) ? array_values(Fs::readJson($this->queueFile())) : [];
    }

    /**
     * Sends the queued addresses. Returns the result (also kept as status()), or null when there was nothing to do.
     * @return array{at: string, ok: bool, count: int, status: int, message: string}|null
     */
    public function send(): ?array
    {
        $urls = $this->queued();
        if (!$this->enabled() || $urls === []) {
            return null;
        }
        $base = rtrim((string) $this->app->config['base_url'], '/');
        if (!$this->app->baseUrlConfigured()) {
            return $this->record(false, count($urls), 0, 'The site address is not set, so nothing was sent.');
        }
        $body = (string) json_encode(['host' => (string) parse_url($base, PHP_URL_HOST), 'key' => $this->settings()['key'],
            'keyLocation' => $this->keyLocation(), 'urlList' => $urls], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        try {
            $res = ($this->http ?? new CurlHttpClient(10))->request('POST', self::ENDPOINT,
                ['Content-Type' => 'application/json; charset=utf-8'], $body);
        } catch (\Throwable $e) {
            return $this->record(false, count($urls), 0, $e->getMessage());
        }
        $ok = $res['status'] === 200 || $res['status'] === 202;
        if ($ok) {
            @unlink($this->queueFile());
        }
        return $this->record($ok, count($urls), $res['status'], $ok ? '' : self::explain($res['status']));
    }

    /** @return array{at: string, ok: bool, count: int, status: int, message: string}|null */
    public function status(): ?array
    {
        $file = $this->app->varDir . '/indexnow.json';
        return is_file($file) ? Fs::readJson($file) : null;
    }

    /**
     * Addresses to announce after a live build: pages that are new or whose content changed (by their LastMod
     * fingerprint), and old addresses that now redirect or are gone. Nothing on the first build, which has no
     * earlier state to compare with. Hidden pages are left out, except as old addresses.
     *
     * @param array<string, array{hash: string, date: string}> $prev LastMod state of the previous live build
     * @param array<string, array{hash: string, date: string}> $now
     * @param array{moved: list<array>, gone: list<array>} $redirects the build's redirect report
     * @return list<string>
     */
    public static function changes(Site $site, array $prev, array $now, array $redirects): array
    {
        if ($prev === []) {
            return [];
        }
        $base = rtrim((string) $site->app->config['base_url'], '/');
        $seo = new Seo($site);
        $out = [];
        foreach ($now as $key => $state) {
            if (!empty($state['hidden']) || (($prev[$key]['hash'] ?? null) === $state['hash'] && empty($prev[$key]['hidden']))) {
                continue;
            }
            [$id, $lang] = explode('|', $key, 2);
            $page = $site->page($id, $lang);
            if ($page !== null && $seo->inSitemap($page)) {
                $out[] = $base . $site->path($id, $lang);
            }
        }
        foreach ([...$redirects['moved'], ...$redirects['gone']] as $r) {
            $out[] = $base . $r['from'];
        }
        return array_values(array_unique($out));
    }

    /** Every address in the sitemap (Settings → "Send all pages now"). @return list<string> */
    public static function allPages(Site $site): array
    {
        $base = rtrim((string) $site->app->config['base_url'], '/');
        $seo = new Seo($site);
        $out = [];
        foreach ($site->allPages() as $page) {
            if ($seo->inSitemap($page)) {
                $out[] = $base . $site->path($page->id, $page->lang);
            }
        }
        return $out;
    }

    private function record(bool $ok, int $count, int $status, string $message): array
    {
        $r = ['at' => gmdate('c'), 'ok' => $ok, 'count' => $count, 'status' => $status, 'message' => $message];
        Fs::writeJson($this->app->varDir . '/indexnow.json', $r);
        return $r;
    }

    private static function explain(int $status): string
    {
        return match ($status) {
            400     => 'The request was invalid (HTTP 400).',
            403     => 'The key was not accepted (HTTP 403). The key file may not be reachable on the live site yet.',
            422     => 'Some addresses don\'t belong to this site or the key doesn\'t match (HTTP 422).',
            429     => 'Too many requests (HTTP 429). The addresses stay queued for the next publish.',
            default => "The search engines answered HTTP $status.",
        };
    }

    private function queueFile(): string
    {
        return $this->app->varDir . '/indexnow-queue.json';
    }
}
