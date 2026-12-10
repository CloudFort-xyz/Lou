<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\App;
use Lou\Build\Builder;
use Lou\Env;
use Lou\Http\Request;
use Lou\Plugin\Plugins;
use Lou\Plugin\Stub;
use Lou\Settings;
use Lou\Support\Fs;

/**
 * The admin bar: a slim bar at the top of the live site for people signed in to the admin (Settings → Admin bar,
 * off by default; each user can hide it under Profile). Switching it on enables the official plugin "admin-bar"
 * (plugins/admin-bar), which owns the public files bar.php and bar.css: while it is off they don't exist. The rest
 * stays here, because the admin's own pages and its logout set and clear the cookie.
 *
 * Visitors never get any of it. Live pages stay plain static files, with no script and no link to the admin. While
 * the bar is on, every live build writes a marked region into the web root's .htaccess (`# LOU:ADMIN-BAR`). That
 * region sends page requests that carry the bar cookie to <endpoint>/bar.php (BarEndpoint), which checks the cookie,
 * reads the same static file and adds the bar. Requests without the cookie never reach PHP.
 *
 * The cookie ("ebt", a neutral name that other tools are unlikely to use) holds a signed token: the user, when it was
 * issued, when it expires (as the admin session would: 2 hours without admin activity, never after its 12 hours),
 * signed with the app key and tied to the user's session version. It is HttpOnly, so scripts on the site can't read it.
 * It only shows the bar: every link in the bar still goes through the admin's own login. The web server sends a
 * request to PHP only when the cookie has the token's exact shape (TOKEN_RE), so a stray cookie of another tool never
 * reaches PHP and is never touched. (Lou 0.9.0 called it "ab", a name A/B testing tools use too, and routed any "ab"
 * cookie starting with a digit.)
 *
 * Where it comes from:
 *   - Admin on the site address: every admin page sets or refreshes it, so a site tab shows the bar on its next load.
 *   - Admin on its own address (Security → admin address), a subdomain or an unrelated domain: the admin's site
 *     link goes through bar.php?pass=… once, which sets it on the site address only. (Lou 0.9.0 set it for the
 *     parent domain when the admin was on a subdomain, but then every other subdomain, such as a shop or a landing
 *     page run by someone else, received it too, and with it the bar's admin address and user name. Such a cookie
 *     is removed wherever Lou sees it, see clearLegacy().)
 * Logging out clears it (and makes tokens issued before it worthless, see Users::signOutBar()).
 */
final class AdminBar
{
    public const COOKIE = 'ebt';
    /** The cookie's name in Lou 0.9.0: removed when it holds one of our tokens (clearLegacy()). */
    public const LEGACY_COOKIE = 'ab';
    /** A token's shape, "<expiry>.<issued>.<user in base64url>.<signature>" (token()), for PHP and the web server rules. */
    public const TOKEN_RE = '[0-9]{1,12}\.[0-9]{1,12}\.[A-Za-z0-9_-]{1,100}\.[a-f0-9]{64}';
    public const START = '# LOU:ADMIN-BAR-START';
    public const END = '# LOU:ADMIN-BAR-END';
    /** The longest a token lives: the admin session's own absolute limit. */
    public const TTL = 43200;

    public function __construct(private readonly App $app, private readonly ?int $now = null)
    {
    }

    /** The official plugin that holds the bar's public files. */
    public const PLUGIN = 'admin-bar';

    /** Site-wide switch (Settings → Admin bar, Settings → Plugins): the plugin admin-bar is enabled. */
    public function enabled(): bool
    {
        return Plugins::of($this->app)->isActive(self::PLUGIN);
    }

    /**
     * Turns the bar on or off for the site (enables or disables the plugin, installing the copy that came with Lou
     * when needed) and updates the live site at once: no publish, no rebuild.
     */
    public function setEnabled(bool $on): void
    {
        $installed = Plugins::of($this->app)->get(self::PLUGIN) !== null;
        if ($on && !$installed) {
            Plugins::installSeed($this->app, self::PLUGIN);
        }
        Settings::update($this->app, static function (array $s) use ($on, $installed): array {
            unset($s['admin_bar']);   // the switch before the bar became a plugin
            if ($on || $installed) {
                $s['plugins'] = (array) ($s['plugins'] ?? []);
                $s['plugins'][self::PLUGIN] = ['enabled' => $on] + (array) ($s['plugins'][self::PLUGIN] ?? []);
            }
            return $s;
        });
        Plugins::forget($this->app);
        if ($on && !$this->enabled()) {
            throw new \Lou\LouException(Plugins::of($this->app)->problems()[self::PLUGIN] ?? 'The admin bar plugin could not be loaded');
        }
        $this->apply();
    }

    /** True when the bar is on for the site and this user hasn't hidden it on their Profile. */
    public function showsFor(Prefs $prefs): bool
    {
        return $this->enabled() && $prefs->adminBar !== 'off';
    }

    // ---------------------------------------------------------------- the token

    /** A signed token for $user: "<expiry>.<issued>.<user in base64url>.<signature>". */
    public function token(string $user, int $sv, int $exp): string
    {
        $iat = $this->time();
        $exp = min($exp, $iat + self::TTL);
        $name = rtrim(strtr(base64_encode(strtolower($user)), '+/', '-_'), '=');
        return "$exp.$iat.$name." . $this->sign($exp, $iat, strtolower($user), $sv);
    }

    /**
     * The user a token belongs to, when it is valid now: signed by this install, not expired, issued after the user
     * last logged out, for a user who still exists with the same session version. Null otherwise.
     */
    public function verify(string $token): ?string
    {
        if (!preg_match('/^(\d{1,12})\.(\d{1,12})\.([A-Za-z0-9_-]{1,100})\.([a-f0-9]{64})$/', $token, $m)) {
            return null;
        }
        [$exp, $iat] = [(int) $m[1], (int) $m[2]];
        $user = (string) base64_decode(strtr($m[3], '-_', '+/'), true);
        $now = $this->time();
        if ($user === '' || $exp <= $now || $iat > $now + 60 || $exp > $iat + self::TTL) {
            return null;
        }
        $users = new Users($this->app->varDir . '/users.json');
        $record = $users->get($user);
        if ($record === null || $iat <= $users->barSignedOutAt($user)
            || !hash_equals($this->sign($exp, $iat, $user, (int) ($record['sv'] ?? 0)), $m[4])) {
            return null;
        }
        return $user;
    }

    private function sign(int $exp, int $iat, string $user, int $sv): string
    {
        return hash_hmac('sha256', "admin-bar|$exp|$iat|$user|$sv", Env::load($this->app)->appKey());
    }

    // ---------------------------------------------------------------- the cookie

    /** The cookie's value in a request, or ''. */
    public static function fromRequest(Request $req, string $name = self::COOKIE): string
    {
        foreach (explode(';', $req->header('cookie')) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === $name) {
                return $v;
            }
        }
        return '';
    }

    /**
     * Where the admin can set the cookie itself:
     *   ''    the admin is on the site address (no separate admin address): a plain cookie for this host
     *   null  the admin has its own address: the site link has to hand it over (bar.php?pass=…), so the cookie
     *         lives on the site address only and no other subdomain receives it
     */
    public function cookieDomain(): ?string
    {
        return (string) preg_replace('/:\d+$/', '', (new AdminAccess($this->app))->host()) === '' ? '' : null;
    }

    /**
     * The parent domain Lou 0.9.0 set the cookie for when the admin was on a subdomain of the site's domain
     * (admin.example.com and www.example.com → example.com), so such a cookie can be removed. Null when there is none.
     */
    public function legacyDomain(): ?string
    {
        $admin = strtolower((string) preg_replace('/:\d+$/', '', (new AdminAccess($this->app))->host()));
        $site = strtolower((string) parse_url((string) $this->app->config['base_url'], PHP_URL_HOST));
        if ($admin === '' || $site === '' || !$this->app->baseUrlConfigured() || filter_var($site, FILTER_VALIDATE_IP)) {
            return null;
        }
        if (str_ends_with($admin, ".$site")) {
            return $site;
        }
        $parts = explode('.', $site);
        if (count($parts) >= 3) {
            $parent = implode('.', array_slice($parts, 1));
            if (str_ends_with($admin, ".$parent")) {
                return $parent;
            }
        }
        return null;
    }

    /** A Set-Cookie value for a token. $domain as cookieDomain() gives it ('' = this host only). */
    public static function cookie(string $token, int $exp, bool $https, string $domain = ''): string
    {
        return self::COOKIE . '=' . $token . '; Expires=' . gmdate('D, d M Y H:i:s', $exp) . ' GMT; Path=/'
            . ($domain !== '' ? "; Domain=$domain" : '') . '; HttpOnly; SameSite=Lax' . ($https ? '; Secure' : '');
    }

    /** A Set-Cookie value that removes the cookie. */
    public static function clear(bool $https, string $domain = '', string $name = self::COOKIE): string
    {
        return $name . '=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/'
            . ($domain !== '' ? "; Domain=$domain" : '') . '; HttpOnly; SameSite=Lax' . ($https ? '; Secure' : '');
    }

    /**
     * Set-Cookie values that remove a Lou 0.9.0 cookie ("ab") from this browser: for this host, and for the parent domain
     * it was set for (legacyDomain()). Only when the request has one that holds one of our tokens, so an "ab" cookie of
     * another tool (A/B tests) stays.
     * @return list<string>
     */
    public function clearLegacy(Request $req, bool $https): array
    {
        if (!preg_match('/^' . self::TOKEN_RE . '$/', self::fromRequest($req, self::LEGACY_COOKIE))) {
            return [];
        }
        $legacy = $this->legacyDomain();
        return [self::clear($https, '', self::LEGACY_COOKIE), ...($legacy !== null ? [self::clear($https, $legacy, self::LEGACY_COOKIE)] : [])];
    }

    // ---------------------------------------------------------------- .htaccess and other web servers

    /** The marked region for the web root's .htaccess. */
    public function region(): string
    {
        if (!$this->enabled()) {
            return self::START . "\n    # (the admin bar is off)\n    " . self::END;
        }
        $dir = (string) $this->app->config['endpoint_dir'];
        $conds = "    RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n"
            . "    RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)\$\n"
            . "    RewriteCond %{HTTP_COOKIE} (^|;\\s*)" . self::COOKIE . '=' . self::TOKEN_RE . "(;|\$)\n"
            . "    RewriteCond %{REQUEST_URI} !^/(" . preg_quote($dir, '/') . "|assets)/\n";
        return self::START . "\n"
            . "    # Admin bar: page requests from people signed in to the admin (they carry its cookie) go to $dir/bar.php,\n"
            . "    # which adds the bar to the same static page. Everyone else gets the static file. Settings → Admin bar.\n"
            . $conds . "    RewriteCond %{REQUEST_FILENAME} -f\n    RewriteRule \\.html\$ $dir/bar.php [L]\n"
            . $conds . "    RewriteCond %{REQUEST_FILENAME}/index.html -f\n    RewriteRule (^|/)\$ $dir/bar.php [L]\n"
            . '    ' . self::END;
    }

    /** $htaccess with its admin bar region replaced, or null when it has none (built by an older Lou). */
    public static function replaceRegion(string $htaccess, string $region): ?string
    {
        $re = '/' . preg_quote(self::START, '/') . '.*?' . preg_quote(self::END, '/') . '/s';
        if (!preg_match($re, $htaccess)) {
            return null;
        }
        return (string) preg_replace_callback($re, static fn (): string => $region, $htaccess, 1);
    }

    /**
     * Puts the current state into the live site: the .htaccess region, and bar.php and bar.css in the endpoint folder
     * (written while on, removed while off). A site built before the bar existed is rebuilt once.
     */
    public function apply(): void
    {
        $file = $this->app->outputDir() . '/.htaccess';
        if (!is_file($file)) {
            return;   // nothing published yet: the first build writes the region
        }
        $now = (string) file_get_contents($file);
        $new = self::replaceRegion($now, $this->region());
        if ($new === null) {
            (new Builder(new App($this->app->root)))->build();
            return;
        }
        $dir = $this->app->outputDir() . $this->app->endpoint();
        $plugin = Plugins::of($this->app)->get(self::PLUGIN);
        if ($this->enabled() && $plugin !== null && is_dir($dir)) {
            // the files first, so the rule never points at a missing bar.php
            Fs::write("$dir/bar.php", Stub::source($this->app->root, self::PLUGIN, 'bar'));
            Fs::copyFile("$plugin->dir/public/bar.css", "$dir/bar.css");
        }
        if ($new !== $now) {
            Fs::write($file, $new);
            @chmod($file, 0644);
        }
        if (!$this->enabled()) {
            @unlink("$dir/bar.php");
            @unlink("$dir/bar.css");
        }
    }

    /**
     * The lines for nginx's server block (once). bar.php itself checks whether the bar is on, so the switch works
     * without touching nginx. Needs the location that already runs the endpoint folder's PHP (the forms use it).
     */
    public function nginx(): string
    {
        $dir = (string) $this->app->config['endpoint_dir'];
        return "# Admin bar (Lou admin → Settings → Admin bar). Inside server { }, before the location blocks.\n"
            . "set \$adminbar \"\";\n"
            . "if (\$cookie_" . self::COOKIE . ' ~ "^' . self::TOKEN_RE . '$") { set $adminbar "1"; }' . "\n"
            . "if (\$request_method !~ \"^(GET|HEAD)\$\") { set \$adminbar \"\"; }\n"
            . "if (\$uri !~ \"(/|\\.html)\$\") { set \$adminbar \"\"; }\n"
            . "if (\$uri ~ \"^/($dir|assets)/\") { set \$adminbar \"\"; }\n"
            . "if (\$adminbar) { rewrite ^ /$dir/bar.php last; }\n";
    }

    /** The same for a Caddyfile site block (once), before php_fastcgi and file_server. */
    public function caddy(): string
    {
        $dir = (string) $this->app->config['endpoint_dir'];
        return "# Admin bar (Lou admin → Settings → Admin bar). Inside the site block, before php_fastcgi and file_server.\n"
            . "@adminbar {\n"
            . "    header_regexp Cookie (^|;\\s*)" . self::COOKIE . '=' . self::TOKEN_RE . "(;|\$)\n"
            . "    method GET HEAD\n"
            . "    path_regexp (/|\\.html)\$\n"
            . "    not path /$dir/* /assets/*\n"
            . "}\n"
            . "rewrite @adminbar /$dir/bar.php\n";
    }

    // ---------------------------------------------------------------- adding the bar to a page

    /** Adds the bar's stylesheet to <head> and the bar itself as the first thing in <body>. */
    public static function inject(string $html, string $bar, string $cssUrl): string
    {
        $link = '<link rel="stylesheet" href="' . htmlspecialchars($cssUrl, ENT_QUOTES) . '">';
        $html = preg_match('#</head\s*>#i', $html)
            ? (string) preg_replace_callback('#</head\s*>#i', static fn (): string => $link . "\n</head>", $html, 1)
            : $link . "\n" . $html;
        if (preg_match('#<body\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1] + strlen($m[0][0]);
            return substr($html, 0, $at) . "\n" . $bar . substr($html, $at);
        }
        return $bar . "\n" . $html;
    }

    private function time(): int
    {
        return $this->now ?? time();
    }
}
