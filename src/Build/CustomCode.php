<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\LouException;

/**
 * Admin-supplied HTML for the live site (analytics, tag managers, chat widgets), kept in site/code.json:
 *
 *   {"head": "<script …>", "body": "<noscript …>", "csp": {"connect-src": "https://example.com", …}}
 *
 * "head" goes just before </head> and "body" just before </body> on every page of live builds. Previews and the
 * editor never get it: they are served from the admin's own folder, where third-party scripts must not run.
 *
 * The site's Content-Security-Policy would block most of these snippets, so live builds add what the code needs:
 * a sha256 hash for each inline <script> / <style>, the origins of <script src>, <iframe src>, <img src> and
 * stylesheet links, plus any sources the admin lists under "csp". Sources end up in .htaccess, so they are
 * checked strictly: hosts, origins, a few schemes and keywords, nothing that could close the header value.
 */
final class CustomCode
{
    public const FILE = 'code.json';
    /** The live site's Content-Security-Policy (setting csp in var/settings.json, Admin → Security). */
    public const CSP_STRICT = 'strict';
    public const CSP_REPORT = 'report-only';
    public const CSP_OFF = 'off';
    public const CSP_MODES = [self::CSP_STRICT, self::CSP_REPORT, self::CSP_OFF];
    public const MAX = 65536;
    /** Directives the admin can extend, in the order the admin page shows them. */
    public const DIRECTIVES = ['script-src', 'connect-src', 'img-src', 'frame-src', 'style-src', 'font-src'];
    private const KEYWORDS = ["'unsafe-inline'", "'unsafe-eval'", "'wasm-unsafe-eval'"];
    private const SCHEMES = ['https:', 'data:', 'blob:', 'wss:'];
    /** What the CSP blocks whatever we allow: pattern => note for the admin (translated there). */
    public const BLOCKED = [
        '/<[a-z][^>]*\son[a-z]+\s*=/i' => 'Inline event handlers (onload=, onclick= and the like) are blocked by the security policy. Ask the provider for a version without them.',
        '/<[a-z][^>]*\sstyle\s*=/i'     => 'Style attributes (style=…) are blocked by the security policy, so those elements show without that styling.',
        '/\bjavascript:/i'               => 'javascript: links are blocked by the security policy.',
    ];

    /** @param array<string, list<string>> $csp extra sources per directive */
    public function __construct(
        public readonly string $head = '',
        public readonly string $body = '',
        public readonly array $csp = [],
    ) {
    }

    /** Reads site/code.json. A missing file is empty code; a broken one throws (validate() reports it first). */
    public static function load(string $siteDir): self
    {
        $file = rtrim($siteDir, '/') . '/' . self::FILE;
        if (!is_file($file)) {
            return new self();
        }
        $problems = self::check((string) file_get_contents($file));
        if ($problems) {
            throw new LouException(implode('; ', $problems));
        }
        return self::fromArray((array) json_decode((string) file_get_contents($file), true));
    }

    /**
     * Builds it from admin input: code as typed, extra sources as space- or newline-separated text per directive.
     * @param array<string, string> $csp
     */
    public static function fromInput(string $head, string $body, array $csp): self
    {
        $sources = [];
        foreach (self::DIRECTIVES as $d) {
            $list = preg_split('/[\s,]+/', trim((string) ($csp[$d] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($list) {
                $sources[$d] = array_values(array_unique($list));
            }
        }
        $code = new self(self::normaliseCode($head), self::normaliseCode($body), $sources);
        $problems = self::problems($code->toArray());
        if ($problems) {
            throw new LouException(implode(' ', $problems));
        }
        return $code;
    }

    /** @return list<string> problems with the contents of a code.json (empty = OK) */
    public static function check(string $json): array
    {
        $data = json_decode($json, true);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            return [self::FILE . ' must be a JSON object with "head", "body" and "csp"'];
        }
        return self::problems($data);
    }

    public function isEmpty(): bool
    {
        return $this->head === '' && $this->body === '' && $this->csp === [];
    }

    /** @return array{head: string, body: string, csp: array<string, list<string>>} */
    public function toArray(): array
    {
        return ['head' => $this->head, 'body' => $this->body, 'csp' => $this->csp];
    }

    public function json(): string
    {
        $data = $this->toArray();
        if ($data['csp'] === []) {
            $data['csp'] = new \stdClass();
        }
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** Puts the code into a rendered page. @param list<string> $warnings gets a note when a tag is missing */
    public function inject(string $html, array &$warnings = []): string
    {
        if ($this->head !== '') {
            $at = stripos($html, '</head>');
            if ($at === false) {
                $warnings[] = 'A page has no </head>, so the custom head code was left out of it';
            } else {
                $html = substr_replace($html, $this->head . "\n", $at, 0);
            }
        }
        if ($this->body !== '') {
            $at = strripos($html, '</body>');
            if ($at === false) {
                $warnings[] = 'A page has no </body>, so the custom body code was left out of it';
            } else {
                $html = substr_replace($html, $this->body . "\n", $at, 0);
            }
        }
        return $html;
    }

    /**
     * Everything the code needs added to the CSP: found in the code, then the admin's own sources.
     * @return array<string, list<string>>
     */
    public function sources(): array
    {
        $code = $this->head . "\n" . $this->body;
        $add = [];
        $put = static function (string $directive, string $source) use (&$add): void {
            if (!in_array($source, $add[$directive] ?? [], true)) {
                $add[$directive][] = $source;
            }
        };
        // inline scripts and styles: allowed by hash, so 'unsafe-inline' is never needed for them
        foreach (['script' => 'script-src', 'style' => 'style-src'] as $tag => $directive) {
            preg_match_all('#<' . $tag . '\b([^>]*)>(.*?)</' . $tag . '\s*>#is', $code, $m, PREG_SET_ORDER);
            foreach ($m as [, $attrs, $inner]) {
                if (self::attr($attrs, 'src') === null && trim($inner) !== '') {
                    $put($directive, "'sha256-" . base64_encode(hash('sha256', $inner, true)) . "'");
                }
            }
        }
        // external files: allowed by origin (scheme + host + port)
        preg_match_all('#<(script|iframe|img|link)\b([^>]*)>#i', $code, $m, PREG_SET_ORDER);
        foreach ($m as [, $tag, $attrs]) {
            $tag = strtolower($tag);
            if ($tag === 'link' && !preg_match('/\bstylesheet\b/i', (string) self::attr($attrs, 'rel'))) {
                continue;
            }
            $origin = self::origin((string) self::attr($attrs, $tag === 'link' ? 'href' : 'src'));
            if ($origin !== null) {
                $put(['script' => 'script-src', 'iframe' => 'frame-src', 'img' => 'img-src', 'link' => 'style-src'][$tag], $origin);
            }
        }
        foreach ($this->csp as $directive => $list) {
            foreach ($list as $source) {
                $put($directive, $source);
            }
        }
        return $add;
    }

    /** Adds sources to the Content-Security-Policy header in an .htaccess (directives it lacks start from 'self'). */
    public static function extendCsp(string $htaccess, array $sources): string
    {
        if ($sources === []) {
            return $htaccess;
        }
        return (string) preg_replace_callback('/(Header\s+always\s+set\s+Content-Security-Policy\s+")([^"]*)(")/i',
            static fn (array $m): string => $m[1] . self::extendPolicy($m[2], $sources) . $m[3], $htaccess);
    }

    /**
     * Applies the csp setting to the web root's .htaccess: strict keeps the header, report-only sends it as
     * Content-Security-Policy-Report-Only (browsers log what it would block, nothing is blocked), off drops it.
     */
    public static function cspMode(string $htaccess, string $mode): string
    {
        return match ($mode) {
            self::CSP_REPORT => (string) preg_replace('/(Header\s+always\s+set\s+)Content-Security-Policy(\s+")/i', '$1Content-Security-Policy-Report-Only$2', $htaccess),
            self::CSP_OFF    => (string) preg_replace('/^[ \t]*Header\s+always\s+set\s+Content-Security-Policy\s+"[^"]*"[^\n]*\n/mi',
                "    # Content-Security-Policy turned off in Admin → Security\n", $htaccess),
            default          => $htaccess,
        };
    }

    public static function validMode(mixed $mode): string
    {
        return in_array($mode, self::CSP_MODES, true) ? $mode : self::CSP_STRICT;
    }

    /** @param array<string, list<string>> $sources */
    public static function extendPolicy(string $policy, array $sources): string
    {
        $directives = [];
        foreach (array_filter(array_map('trim', explode(';', $policy))) as $part) {
            $words = preg_split('/\s+/', $part) ?: [];
            $directives[strtolower((string) array_shift($words))] = $words;
        }
        foreach ($sources as $directive => $list) {
            if (!in_array($directive, self::DIRECTIVES, true)) {
                continue;
            }
            $current = $directives[$directive] ?? ["'self'"];
            foreach ($list as $s) {
                if (self::validSource($s) && !in_array($s, $current, true)) {
                    $current[] = $s;
                }
            }
            $directives[$directive] = $current;
        }
        return implode('; ', array_map(static fn (string $k, array $v): string => trim($k . ' ' . implode(' ', $v)), array_keys($directives), $directives));
    }

    /**
     * Things in the code that the CSP blocks whatever we allow (inline event handlers, style attributes,
     * javascript: links), so the admin hears about it instead of wondering why the tracker doesn't work.
     * @return list<string> short English notes
     */
    public function blocked(): array
    {
        $code = $this->head . "\n" . $this->body;
        return array_values(array_filter(self::BLOCKED, static fn (string $pattern): bool => (bool) preg_match($pattern, $code), ARRAY_FILTER_USE_KEY));
    }

    public static function validSource(string $s): bool
    {
        return in_array($s, self::KEYWORDS, true) || in_array($s, self::SCHEMES, true)
            || (bool) preg_match("/^'sha(256|384|512)-[A-Za-z0-9+\/]+={0,2}'$/", $s)
            || (bool) preg_match('#^((https?|wss?)://)?(\*\.)?[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*(:(\d{1,5}|\*))?(/[A-Za-z0-9._~/-]*)?$#i', $s)
            && str_contains($s, '.') && !str_contains($s, '..');
    }

    // ------------------------------------------------------------------ internals

    private static function fromArray(array $data): self
    {
        $csp = [];
        foreach ((array) ($data['csp'] ?? []) as $d => $list) {
            $csp[(string) $d] = array_values(array_map('strval', (array) $list));
        }
        return new self(self::normaliseCode((string) ($data['head'] ?? '')), self::normaliseCode((string) ($data['body'] ?? '')), $csp);
    }

    /** @return list<string> */
    private static function problems(array $data): array
    {
        $problems = [];
        foreach (array_diff(array_keys($data), ['head', 'body', 'csp']) as $k) {
            $problems[] = self::FILE . ": unknown key '$k' (use head, body and csp)";
        }
        foreach (['head', 'body'] as $k) {
            $v = $data[$k] ?? '';
            if (!is_string($v)) {
                $problems[] = self::FILE . ": '$k' must be a string of HTML";
            } elseif (strlen($v) > self::MAX) {
                $problems[] = self::FILE . ": '$k' is too long (max 64 KB)";
            } elseif (!mb_check_encoding($v, 'UTF-8')) {
                $problems[] = self::FILE . ": '$k' is not valid UTF-8";
            } elseif (preg_match('#</?(html|head|body)\b#i', $v)) {
                $problems[] = "The code for '$k' contains an <html>, <head> or <body> tag. Paste only the snippet that goes inside the page.";
            }
        }
        $csp = $data['csp'] ?? [];
        if (!is_array($csp)) {
            return [...$problems, self::FILE . ": 'csp' must be an object of directive => list of sources"];
        }
        foreach ($csp as $directive => $list) {
            if (!in_array($directive, self::DIRECTIVES, true)) {
                $problems[] = "Unknown CSP directive '$directive' (use " . implode(', ', self::DIRECTIVES) . ')';
                continue;
            }
            foreach (is_array($list) ? $list : [$list] as $s) {
                if (!is_string($s) || !self::validSource($s)) {
                    $problems[] = 'Not an allowed ' . $directive . ' source: ' . (is_string($s) ? $s : gettype($s))
                        . ". Use addresses such as https://example.com or *.example.com.";
                }
            }
        }
        return $problems;
    }

    /** Browsers turn CRLF into LF before hashing inline scripts, so the stored code uses LF only. */
    private static function normaliseCode(string $code): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $code));
    }

    private static function attr(string $attrs, string $name): ?string
    {
        return preg_match('/(?:^|\s)' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attrs, $m)
            ? html_entity_decode($m[1] . ($m[2] ?? '') . ($m[3] ?? ''), ENT_QUOTES | ENT_HTML5) : null;
    }

    private static function origin(string $url): ?string
    {
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }
        $p = parse_url($url);
        if (!is_array($p) || !in_array(strtolower($p['scheme'] ?? ''), ['https', 'http'], true) || empty($p['host'])) {
            return null;
        }
        $origin = strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
        return self::validSource($origin) ? $origin : null;
    }
}
