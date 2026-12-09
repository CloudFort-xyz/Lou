<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\LouException;

/**
 * The live site's Permissions-Policy header: which browser features (camera, microphone, location) the site's pages,
 * and the frames they embed, may ask the visitor for. All off by default; an admin can allow each one for the site
 * itself, or for the site and some outside addresses (a chat widget or a map in a frame), on Admin → Security.
 *
 * Stored as `permissions` in var/settings.json, a setting of this server: site files and assistants can't change it.
 * Shape: ["camera" => "self", "microphone" => ["https://chat.example.com"]]. A missing feature is off; a list
 * means the site itself plus those origins.
 */
final class PermissionsPolicy
{
    /** The features an admin can turn on, in the order they are shown and written. */
    public const FEATURES = ['camera', 'microphone', 'geolocation'];

    public const OFF = 'off';
    public const SELF = 'self';
    public const ORIGINS = 'origins';

    /** At most this many outside addresses per feature: a header that grows without end is a mistake. */
    public const MAX_ORIGINS = 10;

    /** @param array<string, list<string>|'self'> $features */
    private function __construct(private readonly array $features)
    {
    }

    /** From var/settings.json (anything unexpected counts as off). */
    public static function fromSettings(mixed $stored): self
    {
        $features = [];
        foreach (self::FEATURES as $f) {
            $v = is_array($stored) ? ($stored[$f] ?? null) : null;
            if ($v === self::SELF) {
                $features[$f] = self::SELF;
            } elseif (is_array($v)) {
                $origins = array_values(array_unique(array_filter(array_map(static fn ($o): ?string => is_string($o) ? self::origin($o) : null, $v))));
                $features[$f] = $origins === [] ? self::SELF : array_slice($origins, 0, self::MAX_ORIGINS);
            }
        }
        return new self($features);
    }

    /**
     * From the Security form: mode[feature] is off, self or origins; origins[feature] is one address per line
     * (full addresses such as https://chat.example.com/widget.js are cut down to their origin).
     * @param array<string, mixed> $modes
     * @param array<string, mixed> $origins
     * @throws LouException naming the address that is not an https origin
     */
    public static function fromInput(array $modes, array $origins): self
    {
        $features = [];
        foreach (self::FEATURES as $f) {
            $mode = (string) ($modes[$f] ?? self::OFF);
            if ($mode === self::SELF) {
                $features[$f] = self::SELF;
            } elseif ($mode === self::ORIGINS) {
                $list = [];
                foreach (preg_split('/[\s,]+/', (string) ($origins[$f] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
                    $o = self::origin($line) ?? throw new LouException("“{$line}” is not an https:// address");
                    $list[$o] = true;
                }
                if (count($list) > self::MAX_ORIGINS) {
                    throw new LouException('At most ' . self::MAX_ORIGINS . ' addresses per feature');
                }
                $features[$f] = $list === [] ? self::SELF : array_keys($list);
            } elseif ($mode !== self::OFF) {
                throw new LouException('Unknown setting');
            }
        }
        return new self($features);
    }

    /** @return array<string, list<string>|'self'>|null what goes into var/settings.json (null: all off, nothing stored) */
    public function toSettings(): ?array
    {
        return $this->features === [] ? null : $this->features;
    }

    public function mode(string $feature): string
    {
        $v = $this->features[$feature] ?? null;
        return $v === null ? self::OFF : ($v === self::SELF ? self::SELF : self::ORIGINS);
    }

    /** @return list<string> the outside origins allowed for a feature */
    public function origins(string $feature): array
    {
        $v = $this->features[$feature] ?? null;
        return is_array($v) ? $v : [];
    }

    /** @return list<string> features that are not off */
    public function allowed(): array
    {
        return array_keys($this->features);
    }

    /** @return list<string> every outside origin, for the CSP's frame-src (they only matter as frames) */
    public function frameOrigins(): array
    {
        $all = [];
        foreach ($this->features as $v) {
            foreach (is_array($v) ? $v : [] as $o) {
                $all[$o] = true;
            }
        }
        return array_keys($all);
    }

    /** The allowlist of one feature as the header writes it: (), (self) or (self "https://…"). */
    public function allowlist(string $feature): string
    {
        $v = $this->features[$feature] ?? null;
        if ($v === null) {
            return '()';
        }
        return '(' . implode(' ', ['self', ...array_map(static fn (string $o): string => '"' . $o . '"', is_array($v) ? $v : [])]) . ')';
    }

    /**
     * Writes the features into the Permissions-Policy header of an .htaccess (stubs/.htaccess). Features the header
     * already lists get the new allowlist in place; missing ones are added; the rest of the header stays as it is.
     * The quotes around origins are escaped for Apache's quoted argument (\"), which Apache and LiteSpeed unescape.
     */
    public function apply(string $htaccess): string
    {
        return (string) preg_replace_callback('/(Header\s+always\s+set\s+Permissions-Policy\s+")((?:[^"\\\\]|\\\\.)*)(")/i', function (array $m): string {
            $parts = array_values(array_filter(array_map('trim', explode(',', str_replace('\\"', '"', $m[2]))), 'strlen'));
            $seen = [];
            foreach ($parts as $i => $part) {
                $name = strtolower(trim(explode('=', $part, 2)[0]));
                if (in_array($name, self::FEATURES, true)) {
                    $parts[$i] = $name . '=' . $this->allowlist($name);
                    $seen[$name] = true;
                }
            }
            foreach (self::FEATURES as $f) {
                if (!isset($seen[$f])) {
                    $parts[] = $f . '=' . $this->allowlist($f);
                }
            }
            return $m[1] . str_replace('"', '\\"', implode(', ', $parts)) . $m[3];
        }, $htaccess);
    }

    /**
     * An https origin (scheme, host, optional port), lowercased, or null. A full address is cut down to its origin.
     * Strict on purpose: the result goes into .htaccess.
     */
    public static function origin(string $s): ?string
    {
        $s = trim($s);
        if (!preg_match('#^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+)(:(\d{1,5}))?(?:[/?\#][^\s"\\\\]*)?$#i', $s, $m)) {
            return null;
        }
        $port = $m[6] ?? '';
        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            return null;
        }
        return 'https://' . strtolower($m[1]) . ($port !== '' && $port !== '443' ? ':' . $port : '');
    }
}
