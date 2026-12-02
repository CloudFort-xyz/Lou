<?php

declare(strict_types=1);

namespace Lou\Http;

use Lou\LouException;
use Lou\Support\Fs;

/**
 * Checks the token Cloudflare Access adds to every request it let through (the Cf-Access-Jwt-Assertion header).
 *
 * Why: a Host header is written by whoever sends the request. Anyone can send "Host: admin.example.com" straight to
 * the server's IP address and never pass Cloudflare, and shared hosting can't firewall the server to Cloudflare only.
 * The token is a JWT signed (RS256) with the Access team's private key, so only a request that really passed Access
 * carries a valid one. Checked here: the signature against the team's published keys, the issuer (the team domain),
 * the audience (the Access application's AUD tag) and the expiry.
 *
 * The team's public keys (https://<team>.cloudflareaccess.com/cdn-cgi/access/certs) are cached in var/. They are
 * fetched again after KEY_TTL, or when a token names a key the cache doesn't have (Cloudflare rotates them), at most
 * once per REFETCH_GAP. When a fetch fails, the cached keys keep working; with no keys at all every token fails.
 */
final class CloudflareAccess
{
    public const HEADER = 'cf-access-jwt-assertion';
    private const KEY_TTL = 21600;
    private const REFETCH_GAP = 300;
    /** Seconds of clock difference allowed between Cloudflare and this server. */
    private const LEEWAY = 60;

    private string $failure = '';

    public function __construct(
        private readonly string $team,
        private readonly string $aud,
        private readonly string $cacheFile,
        private readonly HttpClient $http,
        private readonly int $now,
    ) {
    }

    /**
     * "acme", "acme.cloudflareaccess.com" or "https://acme.cloudflareaccess.com/" → acme.cloudflareaccess.com
     * @throws LouException
     */
    public static function normalizeTeam(string $team): string
    {
        $team = strtolower(trim($team));
        $team = (string) preg_replace('#^https?://#', '', $team);
        $team = rtrim($team, '/');
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/', $team)) {
            $team .= '.cloudflareaccess.com';
        }
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,62}\.cloudflareaccess\.com$/', $team)) {
            throw new LouException('The team domain must look like acme.cloudflareaccess.com');
        }
        return $team;
    }

    /** @throws LouException */
    public static function normalizeAud(string $aud): string
    {
        $aud = strtolower(trim($aud));
        if (!preg_match('/^[a-f0-9]{64}$/', $aud)) {
            throw new LouException('The application audience (AUD) tag is 64 letters and digits, copied from the Access application');
        }
        return $aud;
    }

    /** Why the last verify() failed, for the error log (never shown to visitors). */
    public function failure(): string
    {
        return $this->failure;
    }

    /** @return array<string, mixed>|null the token's claims when it is valid, else null (see failure()) */
    public function verify(string $jwt): ?array
    {
        $this->failure = '';
        $parts = explode('.', trim($jwt));
        if ($jwt === '' || count($parts) !== 3) {
            return $this->fail($jwt === '' ? 'no Access token (is Cloudflare Access in front of this address?)' : 'malformed token');
        }
        [$h, $p, $s] = $parts;
        $header = json_decode(self::b64($h), true);
        $claims = json_decode(self::b64($p), true);
        $sig = self::b64($s);
        if (!is_array($header) || !is_array($claims) || $sig === '') {
            return $this->fail('malformed token');
        }
        if (($header['alg'] ?? '') !== 'RS256') {
            return $this->fail('unexpected algorithm');
        }
        $kid = (string) ($header['kid'] ?? '');
        $pem = $this->key($kid);
        if ($pem === null) {
            return $this->fail("no public key '$kid' for {$this->team}");
        }
        $key = @openssl_pkey_get_public($pem);
        if ($key === false || openssl_verify("$h.$p", $sig, $key, OPENSSL_ALGO_SHA256) !== 1) {
            return $this->fail('bad signature');
        }
        if (($claims['iss'] ?? '') !== 'https://' . $this->team) {
            return $this->fail('issued by another team');
        }
        if (!in_array($this->aud, (array) ($claims['aud'] ?? []), true)) {
            return $this->fail('made for another Access application (AUD tag)');
        }
        if (!is_int($claims['exp'] ?? null) || $claims['exp'] < $this->now - self::LEEWAY) {
            return $this->fail('expired');
        }
        if ((int) ($claims['nbf'] ?? 0) > $this->now + self::LEEWAY) {
            return $this->fail('not valid yet');
        }
        return $claims;
    }

    private function fail(string $why): ?array
    {
        $this->failure = $why;
        return null;
    }

    /** PEM public key or certificate for a key id, from the cache or a fresh fetch. */
    private function key(string $kid): ?string
    {
        $cache = is_file($this->cacheFile) ? json_decode((string) file_get_contents($this->cacheFile), true) : null;
        if (!is_array($cache) || ($cache['team'] ?? '') !== $this->team) {
            $cache = ['team' => $this->team, 'fetched' => 0, 'tried' => 0, 'keys' => []];
        }
        $known = isset($cache['keys'][$kid]);
        $stale = $this->now - (int) $cache['fetched'] > self::KEY_TTL;
        if ((!$known || $stale) && $this->now - (int) ($cache['tried'] ?? 0) >= self::REFETCH_GAP) {
            $cache['tried'] = $this->now;
            $fresh = $this->fetch();
            if ($fresh !== null) {
                $cache['keys'] = $fresh;
                $cache['fetched'] = $this->now;
            }
            try {
                Fs::writeJson($this->cacheFile, $cache);
            } catch (\Throwable) {
                // an unwritable cache only means fetching again next time
            }
        }
        $pem = $cache['keys'][$kid] ?? null;
        return is_string($pem) ? $pem : null;
    }

    /** @return array<string, string>|null kid => PEM certificate */
    private function fetch(): ?array
    {
        try {
            $res = $this->http->request('GET', 'https://' . $this->team . '/cdn-cgi/access/certs', ['Accept' => 'application/json']);
        } catch (\Throwable) {
            return null;
        }
        $data = $res['status'] === 200 ? json_decode($res['body'], true) : null;
        $keys = [];
        foreach ((array) ($data['public_certs'] ?? []) as $c) {
            if (is_array($c) && is_string($c['kid'] ?? null) && is_string($c['cert'] ?? null) && str_contains($c['cert'], '-----BEGIN')) {
                $keys[$c['kid']] = $c['cert'];
            }
        }
        return $keys === [] ? null : $keys;
    }

    private static function b64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }
}
