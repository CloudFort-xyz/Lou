<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\Http\Request;

/**
 * "Known browser" cookie: set when someone logs in, so that browser can still log in to that account while strangers'
 * failed guesses have paused their address or made the account ask for the security check.
 *
 * The value is user.device.expires.signature, HMAC-signed with a key derived from the app key, and bound to the user's
 * session version: a new password or "sign out everywhere" makes old cookies worthless. It proves nothing on its own
 * (the password is still needed); it only decides which limits apply. A browser that gets its own password wrong
 * too often loses the exemption for the hour (AdminApp counts failures per device id).
 *
 * Neutral name, like the session cookie, so it doesn't say which CMS runs the site.
 */
final class KnownBrowser
{
    public const COOKIE = 'kb';
    public const COOKIE_HTTPS = '__Host-kb';
    public const TTL = 180 * 86400;

    private readonly string $key;

    public function __construct(string $appKey, private readonly int $now)
    {
        $this->key = hash_hmac('sha256', 'known-browser', $appKey, true);
    }

    public static function name(bool $https): string
    {
        return $https ? self::COOKIE_HTTPS : self::COOKIE;
    }

    /** The cookie's raw value in this request, or ''. */
    public static function fromRequest(Request $req): string
    {
        $want = self::name($req->https);
        foreach (explode(';', $req->header('cookie')) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === $want && strlen($v) <= 300) {
                return $v;
            }
        }
        return '';
    }

    /** A new cookie value for $user. Keeps the device id of a browser that was already known for this user. */
    public function issue(string $user, int $sessionVersion, ?string $device = null): string
    {
        $device = $device !== null && preg_match('/^[a-f0-9]{32}$/', $device) ? $device : bin2hex(random_bytes(16));
        $u = self::b64(strtolower($user));
        $exp = $this->now + self::TTL;
        return "$u.$device.$exp." . self::b64($this->sign($u, $device, $exp, $sessionVersion));
    }

    /** The device id when $value is a valid, unexpired cookie for $user at this session version; else null. */
    public function device(string $value, string $user, int $sessionVersion): ?string
    {
        $parts = explode('.', $value);
        if (count($parts) !== 4 || !preg_match('/^[a-f0-9]{32}$/', $parts[1]) || !ctype_digit($parts[2])) {
            return null;
        }
        [$u, $device, $exp, $sig] = $parts;
        if ((int) $exp < $this->now || !hash_equals(self::b64($this->sign($u, $device, (int) $exp, $sessionVersion)), $sig)) {
            return null;
        }
        return hash_equals(self::b64(strtolower($user)), $u) ? $device : null;
    }

    /** The user name a cookie value was issued for (unverified: pass it to device() to check), or ''. */
    public static function user(string $value): string
    {
        $u = explode('.', $value)[0];
        $name = preg_match('/^[A-Za-z0-9_-]{1,100}$/', $u) ? (string) base64_decode(strtr($u, '-_', '+/'), true) : '';
        return preg_match('/^[a-z0-9._@-]{2,64}$/', $name) ? $name : '';
    }

    public function header(string $value, bool $https): string
    {
        return self::name($https) . "=$value; Max-Age=" . self::TTL . '; Path=/; HttpOnly; SameSite=Lax' . ($https ? '; Secure' : '');
    }

    private function sign(string $u, string $device, int $exp, int $sessionVersion): string
    {
        return hash_hmac('sha256', "$u|$device|$exp|$sessionVersion", $this->key, true);
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}
