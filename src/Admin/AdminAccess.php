<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\App;
use Lou\Env;
use Lou\Http\CloudflareAccess;
use Lou\Http\CurlHttpClient;
use Lou\Http\HttpClient;
use Lou\Http\Request;
use Lou\LouException;

/**
 * Where the web admin (admin.php, including the assistants' sign-in screen) may be reached. Both settings are optional:
 *
 *   - admin_host: the admin only answers on this address (e.g. admin.example.com, a subdomain or alias pointing at
 *     the same web root). On every other address admin.php is a plain 404, so the site never tells anyone where
 *     its admin is. The public site, forms, previews and the assistants' connection (mcp.php, oauth.php) stay
 *     on the site address.
 *   - cloudflare_access: ['team' => 'acme.cloudflareaccess.com', 'aud' => '<64 hex>']. Every admin request must
 *     carry a valid Cloudflare Access token (see CloudflareAccess). Without it, the separate address only hides
 *     the admin: the Host header is chosen by whoever sends the request. With it, people must pass Access first.
 *     A verified request also gets the visitor's real IP from CF-Connecting-IP (behind Cloudflare, REMOTE_ADDR is
 *     a Cloudflare server, so login limits per IP would otherwise count everyone together). That header is only
 *     believed after the token checks out, because anyone can send it.
 *
 * Both are server settings in var/settings.json (Admin → Security), never in site/config.php. .env.php wins when it
 * has the key, which is also the way back in after a lock-out: 'admin_host' => '' or 'cloudflare_access' => false.
 */
final class AdminAccess
{
    private string $failure = '';

    public function __construct(
        private readonly App $app,
        private readonly ?HttpClient $http = null,
        private readonly ?int $now = null,
    ) {
    }

    /**
     * "admin.example.com", "https://Admin.Example.com/" or "admin.example.com:8443" → admin.example.com[:port]
     * @throws LouException
     */
    public static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = (string) preg_replace('#^https?://#', '', $host);
        $host = rtrim($host, '/');
        if (!preg_match('/^(?=.{1,253}(:|$))([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}(:\d{1,5})?$/', $host)) {
            throw new LouException('The admin address must be a host name such as admin.example.com (no path)');
        }
        return $host;
    }

    /** The admin's own address (host[:port]), or '' when the admin answers on any address. */
    public function host(): string
    {
        $env = $this->env('admin_host');
        $value = $env ?? ($this->app->settings()['admin_host'] ?? '');
        if (!is_string($value) || $value === '') {
            return '';
        }
        try {
            return self::normalizeHost($value);
        } catch (LouException) {
            // a typo must not open the admin on every address
            return 'invalid.invalid';
        }
    }

    /** @return array{team: string, aud: string}|null */
    public function cloudflare(): ?array
    {
        $env = $this->env('cloudflare_access');
        $value = $env ?? ($this->app->settings()['cloudflare_access'] ?? null);
        if (!is_array($value) || ($value['team'] ?? '') === '' && ($value['aud'] ?? '') === '') {
            return null;
        }
        try {
            return ['team' => CloudflareAccess::normalizeTeam((string) ($value['team'] ?? '')), 'aud' => CloudflareAccess::normalizeAud((string) ($value['aud'] ?? ''))];
        } catch (LouException) {
            return ['team' => 'invalid.cloudflareaccess.com', 'aud' => str_repeat('0', 64)];   // fail closed
        }
    }

    /** True when .env.php sets this key, so the Security page can't change it. */
    public function fromEnv(string $key): bool
    {
        return $this->env($key) !== null;
    }

    /** scheme://host of the admin when it has its own address (the site address's scheme, https by default), else ''. */
    public function origin(): string
    {
        $host = $this->host();
        if ($host === '') {
            return '';
        }
        $scheme = parse_url((string) $this->app->config['base_url'], PHP_URL_SCHEME) === 'http' ? 'http' : 'https';
        return "$scheme://$host";
    }

    /** Whether a request was sent to the admin's own address (always true when it has none). */
    public function onAdminHost(Request $req): bool
    {
        $want = $this->host();
        return $want === '' || self::sameHost($want, $req->header('host'));
    }

    /** Whether a Host header names this host[:port] (the port only counts when $want has one). */
    public static function sameHost(string $want, string $hostHeader): bool
    {
        $got = strtolower(trim($hostHeader));
        if (!str_contains($want, ':')) {
            $got = (string) preg_replace('/:\d+$/', '', $got);
        }
        return $got !== '' && hash_equals($want, $got);
    }

    /** Outgoing HTTP for Cloudflare's public keys (tests pass a fake). */
    public function http(): HttpClient
    {
        return $this->http ?? new CurlHttpClient(5);
    }

    /**
     * Checks a request to admin.php. Returns null when it must be refused (answer 404), otherwise the request,
     * with the visitor's IP from Cloudflare once its Access token is verified.
     */
    public function admit(Request $req): ?Request
    {
        $this->failure = '';
        if (!$this->onAdminHost($req)) {
            $this->failure = 'not the admin address';
            return null;
        }
        $cf = $this->cloudflare();
        if ($cf === null) {
            return $req;
        }
        $verifier = new CloudflareAccess($cf['team'], $cf['aud'], $this->app->varDir . '/cloudflare-access.json',
            $this->http(), $this->now ?? time());
        if ($verifier->verify($req->header(CloudflareAccess::HEADER)) === null) {
            $this->failure = 'Cloudflare Access: ' . $verifier->failure();
            return null;
        }
        $ip = $req->header('cf-connecting-ip');
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $req->withIp($ip) : $req;
    }

    /** Why the last admit() refused, for var/error.log. */
    public function failure(): string
    {
        return $this->failure;
    }

    private function env(string $key): mixed
    {
        return is_file($this->app->envFile()) ? Env::load($this->app)->get($key) : null;
    }
}
