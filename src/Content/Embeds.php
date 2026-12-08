<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\Admin\ImageProcessor;
use Lou\App;
use Lou\Http\HttpClient;
use Lou\Support\Fs;

/**
 * Embedded players for oembed fields: YouTube, Vimeo, Spotify and SoundCloud.
 *
 * Pages never load anything from the provider until the visitor asks for it. $v->embed() prints a link to the video
 * with a thumbnail and the title; embed.js swaps in the provider's player when the link is clicked (without
 * JavaScript, the link just opens the provider's page). So there are no third-party requests, cookies or trackers
 * on page load.
 *
 * The title and thumbnail come from the provider's oEmbed endpoint at build time. Results are cached in
 * var/cache/embeds/ (a failed lookup is retried after a day), thumbnails are re-encoded like uploads and written to
 * the build's assets/embeds/. Live builds add the players' origins to the frame-src of the Content-Security-Policy,
 * only for the providers the site actually uses.
 */
final class Embeds
{
    /** id => name, player origin (frame-src), oEmbed endpoint, thumbnail hosts (suffixes), default player size */
    public const PROVIDERS = [
        'youtube'    => ['name' => 'YouTube', 'origin' => 'https://www.youtube-nocookie.com',
            'oembed' => 'https://www.youtube.com/oembed?format=json&url=', 'thumbs' => ['ytimg.com'], 'size' => [560, 315]],
        'vimeo'      => ['name' => 'Vimeo', 'origin' => 'https://player.vimeo.com',
            'oembed' => 'https://vimeo.com/api/oembed.json?url=', 'thumbs' => ['vimeocdn.com'], 'size' => [560, 315]],
        'spotify'    => ['name' => 'Spotify', 'origin' => 'https://open.spotify.com',
            'oembed' => 'https://open.spotify.com/oembed?url=', 'thumbs' => ['scdn.co', 'spotifycdn.com'], 'size' => [560, 352]],
        'soundcloud' => ['name' => 'SoundCloud', 'origin' => 'https://w.soundcloud.com',
            'oembed' => 'https://soundcloud.com/oembed?format=json&url=', 'thumbs' => ['sndcdn.com'], 'size' => [560, 166]],
    ];
    private const RETRY_AFTER = 86400;

    /** @var array<string, true> player origins used in this build */
    private array $origins = [];
    /** @var array<string, string> thumbnail name => cached file, used in this build */
    private array $thumbs = [];
    /** @var list<string> */
    private array $warnings = [];

    /** @param HttpClient|null $http null: only what's cached (nothing is fetched) */
    public function __construct(private readonly App $app, private readonly ?HttpClient $http = null)
    {
    }

    /**
     * What an address embeds, or null when it isn't one of the providers'.
     * @return array{provider: string, id: string, page: string, frame: string}|null
     *         page: the address to link to; frame: the player's address (loaded only on click)
     */
    public static function parse(string $url): ?array
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url) || preg_match('#[\s"\'<>]#', $url)) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $host = preg_replace('/^(www\.|m\.)/', '', $host) ?? $host;

        if (in_array($host, ['youtube.com', 'youtube-nocookie.com', 'youtu.be', 'music.youtube.com'], true)) {
            $id = $host === 'youtu.be' ? ltrim($path, '/')
                : (preg_match('#^/(?:embed|shorts|live|v)/([^/]+)#', $path, $m) ? $m[1] : (string) ($query['v'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
                return null;
            }
            $start = isset($query['t']) && preg_match('/^(\d+)s?$/', (string) $query['t'], $t) ? '&start=' . $t[1] : '';
            return ['provider' => 'youtube', 'id' => $id, 'page' => "https://www.youtube.com/watch?v=$id",
                'frame' => "https://www.youtube-nocookie.com/embed/$id?autoplay=1$start"];
        }
        if ($host === 'vimeo.com' || $host === 'player.vimeo.com') {
            if (!preg_match('#^/(?:video/|channels/[\w-]+/|groups/[\w-]+/videos/)?(\d{5,12})(?:/([0-9a-f]{6,20}))?/?$#', $path, $m)) {
                return null;
            }
            $hash = $m[2] ?? (isset($query['h']) && preg_match('/^[0-9a-f]{6,20}$/', (string) $query['h']) ? (string) $query['h'] : '');
            return ['provider' => 'vimeo', 'id' => $m[1], 'page' => "https://vimeo.com/{$m[1]}" . ($hash !== '' ? "/$hash" : ''),
                'frame' => "https://player.vimeo.com/video/{$m[1]}?dnt=1&autoplay=1" . ($hash !== '' ? "&h=$hash" : '')];
        }
        if ($host === 'open.spotify.com') {
            if (!preg_match('#^/(?:intl-[a-z-]+/)?(?:embed/)?(track|album|playlist|episode|show|artist)/([A-Za-z0-9]{22})/?$#', $path, $m)) {
                return null;
            }
            return ['provider' => 'spotify', 'id' => "{$m[1]}/{$m[2]}", 'page' => "https://open.spotify.com/{$m[1]}/{$m[2]}",
                'frame' => "https://open.spotify.com/embed/{$m[1]}/{$m[2]}"];
        }
        if ($host === 'soundcloud.com') {
            if (!preg_match('#^/[A-Za-z0-9_-]+(?:/(?:sets/)?[A-Za-z0-9_-]+)?/?$#', $path)) {
                return null;
            }
            $page = 'https://soundcloud.com' . rtrim($path, '/');
            return ['provider' => 'soundcloud', 'id' => ltrim(rtrim($path, '/'), '/'), 'page' => $page,
                'frame' => 'https://w.soundcloud.com/player/?url=' . rawurlencode($page) . '&auto_play=true&visual=true'];
        }
        return null;
    }

    /**
     * The title, size and thumbnail of an embed (from the cache, else fetched when this instance may), and notes
     * that the build uses it.
     * @param array{provider: string, id: string, page: string, frame: string} $embed
     * @return array{title: string, width: int, height: int, thumb: ?array{name: string, width: int, height: int}}
     */
    public function info(array $embed): array
    {
        $p = self::PROVIDERS[$embed['provider']];
        $this->origins[$p['origin']] = true;
        $key = substr(sha1($embed['provider'] . ':' . $embed['id']), 0, 16);
        $dir = $this->app->varDir . '/cache/embeds';
        $file = "$dir/$key.json";
        $data = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $stale = $data === [] || (!empty($data['failed']) && time() - (int) ($data['at'] ?? 0) > self::RETRY_AFTER);
        if ($stale && $this->http !== null) {
            $data = $this->fetch($embed, $dir, $key);
            Fs::write($file, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        $thumb = null;
        if (is_string($data['thumb'] ?? null) && preg_match('/^[a-f0-9]{16}\.(webp|png|jpg)$/', $data['thumb'])
            && is_file("$dir/{$data['thumb']}")) {
            $this->thumbs[$data['thumb']] = "$dir/{$data['thumb']}";
            $thumb = ['name' => $data['thumb'], 'width' => (int) ($data['thumb_width'] ?? 0), 'height' => (int) ($data['thumb_height'] ?? 0)];
        }
        return [
            'title'  => is_string($data['title'] ?? null) ? $data['title'] : '',
            'width'  => (int) ($data['width'] ?? 0) ?: $p['size'][0],
            'height' => (int) ($data['height'] ?? 0) ?: $p['size'][1],
            'thumb'  => $thumb,
        ];
    }

    /** @return array<string, mixed> what goes into the cache file */
    private function fetch(array $embed, string $dir, string $key): array
    {
        $p = self::PROVIDERS[$embed['provider']];
        try {
            $res = $this->http->request('GET', $p['oembed'] . rawurlencode($embed['page']), ['Accept' => 'application/json']);
            $json = $res['status'] === 200 ? json_decode($res['body'], true) : null;
            if (!is_array($json)) {
                throw new \RuntimeException("HTTP {$res['status']}");
            }
        } catch (\Throwable $e) {
            $this->warnings[] = "Embedded {$p['name']} address {$embed['page']}: the title and thumbnail could not be fetched ("
                . $e->getMessage() . '). It shows as a plain link; the next build after a day tries again.';
            return ['failed' => true, 'at' => time()];
        }
        $data = [
            'title'  => mb_substr(trim(strip_tags((string) ($json['title'] ?? ''))), 0, 300),
            'width'  => is_numeric($json['width'] ?? null) ? (int) $json['width'] : 0,
            'height' => is_numeric($json['height'] ?? null) ? (int) $json['height'] : 0,
            'at'     => time(),
        ];
        $thumbUrl = (string) ($json['thumbnail_url'] ?? '');
        $thumbHost = strtolower((string) parse_url($thumbUrl, PHP_URL_HOST));
        $trusted = str_starts_with($thumbUrl, 'https://') && array_filter($p['thumbs'],
            fn (string $s): bool => $thumbHost === $s || str_ends_with($thumbHost, ".$s")) !== [];
        if ($trusted && function_exists('imagecreatefromstring')) {
            $tmp = tempnam(sys_get_temp_dir(), 'embed');
            try {
                $img = $this->http->request('GET', $thumbUrl);
                if ($img['status'] === 200 && $tmp !== false && file_put_contents($tmp, $img['body']) !== false) {
                    $r = (new ImageProcessor(1280))->processTo($tmp, "$dir/$key");
                    $data += ['thumb' => $r['file'], 'thumb_width' => $r['width'], 'thumb_height' => $r['height']];
                }
            } catch (\Throwable) {
                // no thumbnail: the link shows the title only
            } finally {
                if ($tmp !== false) {
                    @unlink($tmp);
                }
            }
        }
        return $data;
    }

    /** What this build gathered so far, for a build in parts (Builder::export()). @return array<string, mixed> */
    public function exportState(): array
    {
        return ['origins' => $this->origins, 'thumbs' => $this->thumbs, 'warnings' => $this->warnings];
    }

    /** @param array<string, mixed> $state from exportState() */
    public function importState(array $state): void
    {
        $this->origins = $state['origins'] ?? [];
        $this->thumbs = $state['thumbs'] ?? [];
        $this->warnings = $state['warnings'] ?? [];
    }

    /** @return list<string> player origins this build used, for frame-src */
    public function origins(): array
    {
        return array_keys($this->origins);
    }

    /** Copies the thumbnails this build used to <out>/assets/embeds/. */
    public function writeThumbs(string $outDir): void
    {
        foreach ($this->thumbs as $name => $file) {
            Fs::copyFile($file, "$outDir/assets/embeds/$name");
        }
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }
}
