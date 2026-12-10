<?php

declare(strict_types=1);

namespace Lou\Setup;

use Lou\App;
use Lou\Http\CurlHttpClient;
use Lou\Http\HttpClient;
use Lou\LouException;
use Lou\Support\Fs;

/**
 * Updates an install from a release zip, without Git: Admin → Updates and `php lou update`.
 *
 * The zip comes from the GitHub releases or is uploaded. The admin checks GitHub at most once a day, in the background
 * while an admin has it open (autoCheckDue()), and whenever someone presses "Check for updates"; nothing runs without
 * a signed-in admin. Installs follow the latest stable release, or with 'update_channel' => 'main' in .env.php the
 * pre-release build of the main branch (the MAIN_TAG release, rebuilt and signed by CI on every push to main). It is verified (Release::extract), then only the code is swapped in by the Deployer, the same way
 * `lou deploy` does it: site/, var/, .env.php and the live build are never touched. The new code then needs one
 * rebuild (stubs and the admin's script and styles), which runs in a fresh request or process, never in the one
 * that still has the old classes loaded.
 */
final class Updater
{
    public const REPO = 'Lou-CMS/Lou';
    /**
     * Where the repository lived before. Installs keep trusting release downloads from there and ask there when the
     * current address doesn't answer yet (before a move is done). After a move GitHub redirects the old API address,
     * but the release it returns links its zip under the new address, so both have to be trusted.
     */
    public const FORMER_REPOS = ['CloudFort-xyz/Lou'];
    /** The rolling GitHub pre-release that holds the latest build of main (.github/workflows/main-build.yml). */
    public const MAIN_TAG = 'latest-main';
    public const CHANNELS = ['stable', 'main'];
    private const MAX_DOWNLOAD = 64 * 1024 * 1024;

    private readonly HttpClient $http;

    /**
     * @param string|false|null $publicKey null: this install's release-key.pub, false: don't check signatures
     * @param string            $commit    the commit this code was built from (App::COMMIT; tests pass another)
     * @param string            $sameAs    the release a main build's commit equals (App::SAME_AS_RELEASE)
     * @param string            $version   the version of the running code (App::VERSION; tests pass a main build)
     */
    public function __construct(
        private readonly App $app,
        ?HttpClient $http = null,
        private readonly string|false|null $publicKey = null,
        private readonly string $commit = App::COMMIT,
        private readonly string $sameAs = App::SAME_AS_RELEASE,
        private readonly string $version = App::VERSION,
    ) {
        $this->http = $http ?? new CurlHttpClient(60, true);
    }

    /** The Git commit the running code was built from, '' in a checkout or an older zip. */
    public function commit(): string
    {
        return $this->commit;
    }

    /** For a main build of a released commit: that release's version ("same as release 0.5.0"), else ''. */
    public function sameAsRelease(): string
    {
        return $this->sameAs;
    }

    public function repo(): string
    {
        $repo = (string) ($this->app->config['updates']['repo'] ?? self::REPO);
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            throw new LouException("updates.repo must look like owner/name, not '$repo'");
        }
        return $repo;
    }

    /** The GitHub releases page of the repository updates come from, for downloading a zip by hand. */
    public function releasesPage(): string
    {
        try {
            $repo = $this->repo();
        } catch (LouException) {
            $repo = self::REPO;
        }
        return "https://github.com/$repo/releases";
    }

    /**
     * The repositories release downloads are accepted from: the configured one, plus the former addresses when the
     * install uses the default (an explicit updates.repo trusts only itself).
     * @return list<string>
     */
    public function trustedRepos(): array
    {
        $repo = $this->repo();
        return $repo === self::REPO ? [$repo, ...self::FORMER_REPOS] : [$repo];
    }

    private function trustedUrl(string $url): bool
    {
        foreach ($this->trustedRepos() as $repo) {
            if (str_starts_with($url, "https://github.com/$repo/releases/download/")) {
                return true;
            }
        }
        return false;
    }

    /** Why this install can't update itself from a zip, or null when it can. */
    public function blocked(): ?string
    {
        if (is_dir($this->app->root . '/.git')) {
            return 'This install is a Git checkout. Update it with git (or php lou deploy from your clone) instead.';
        }
        $from = $this->app->varDir . '/deployed-from.json';
        $source = is_file($from) ? (string) (Fs::readJson($from)['source'] ?? '') : '';
        if ($source !== '' && is_file("$source/lou")) {
            return "This install is deployed from the Git clone in $source (php lou deploy). Update that clone instead: "
                . "a zip update here would be overwritten by the next deploy. Delete var/deployed-from.json to switch to zip updates.";
        }
        return null;
    }

    /**
     * Whether this install may install release zips without a valid signature (after a confirmation).
     * Only .env.php can turn it on: it needs FTP/SSH access, so a stolen admin login can't.
     */
    public function unsignedAllowed(): bool
    {
        return \Lou\Env::load($this->app)->get('allow_unsigned_updates') === true;
    }

    /**
     * 'stable' (latest release) or 'main' (pre-release builds of the main branch). Only .env.php can choose main,
     * like allow_unsigned_updates: it is a server decision that needs FTP/SSH access, not site content.
     */
    public function channel(): string
    {
        $channel = \Lou\Env::load($this->app)->get('update_channel') ?? 'stable';
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new LouException("update_channel in .env.php must be 'stable' or 'main', not " . json_encode($channel));
        }
        return $channel;
    }

    /** Main builds are versioned <next>-main.<UTC build time>; their order is the build time, not semver. */
    public static function isMainBuild(string $version): bool
    {
        return (bool) preg_match('/^\d+\.\d+\.\d+-main\.\d{14}$/', $version);
    }

    /** Whether a commit id (the GitHub release's target, a full SHA for builds made by CI) is the one this code was built from. */
    public static function sameCommit(mixed $commit, string $installed): bool
    {
        return is_string($commit) && $installed !== '' && preg_match('/^[0-9a-f]{7,40}$/', $commit = strtolower($commit)) === 1
            && (str_starts_with($commit, $installed) || str_starts_with($installed, $commit));
    }

    private static function buildTime(string $mainVersion): string
    {
        return substr($mainVersion, strrpos($mainVersion, '.') + 1);
    }

    /** @return array{version: string, signature: string} see Release::inspect() */
    public function inspect(string $zipFile): array
    {
        return Release::inspect($zipFile, $this->publicKey);
    }

    public function signaturesChecked(): bool
    {
        return ($this->publicKey === null ? Release::trustedKey() : ($this->publicKey ?: null)) !== null;
    }

    /**
     * Asks GitHub for the latest release and remembers the answer in var/update-check.json.
     * @return array{current: string, version: string, newer: bool, url: string, page: string, published: string, checked: string}
     */
    public function check(): array
    {
        $main = $this->channel() === 'main';
        foreach ($this->trustedRepos() as $repo) {   // a former address answers until the move is done, then redirects
            $res = $this->http->request('GET', "https://api.github.com/repos/$repo/releases/" . ($main ? 'tags/' . self::MAIN_TAG : 'latest'), [
                'Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28',
            ]);
            if ($res['status'] !== 404) {
                break;
            }
        }
        $repo = $this->repo();
        if ($res['status'] === 404) {
            throw new LouException($main ? "$repo has no build of main yet (or one is being published right now, try again in a minute)" : "$repo has no releases yet");
        }
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($data) || !is_string($data['tag_name'] ?? null)) {
            throw new LouException("GitHub did not answer as expected (HTTP {$res['status']})");
        }
        $version = ltrim($data['tag_name'], 'v');
        $url = '';
        foreach ((array) ($data['assets'] ?? []) as $asset) {
            if (!is_array($asset) || !is_string($asset['browser_download_url'] ?? null)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            if ($main && preg_match('/^lou-(.+)\.zip$/', $name, $m) && self::isMainBuild($m[1])) {
                [$version, $url] = [$m[1], $asset['browser_download_url']];   // the tag is fixed, the zip names the build
            } elseif (!$main && $name === "lou-$version.zip") {
                $url = $asset['browser_download_url'];
            }
        }
        if (!$this->trustedUrl($url)) {
            throw new LouException($main ? 'The main build has no lou-<version>-main.<time>.zip attached' : "The latest release ($version) has no lou-$version.zip attached");
        }
        $result = [
            'channel'   => $main ? 'main' : 'stable',
            'current'   => App::VERSION,
            'version'   => $version,
            // main: any other build is the one to have (switching from stable, or a newer push), unless it is the
            // commit this install already runs (a rebuild of main, or the release this install has); stable: semver.
            // Main installs never get a stable release offered: releases are made from main, so the newest
            // main build already holds everything a release does.
            'newer'     => $main ? $version !== App::VERSION && !self::sameCommit($data['target_commitish'] ?? null, $this->commit)
                                   && (!self::isMainBuild(App::VERSION) || self::buildTime($version) > self::buildTime(App::VERSION))
                                 : version_compare($version, App::VERSION, '>'),
            'url'       => $url,
            'page'      => is_string($data['html_url'] ?? null) ? $data['html_url'] : "https://github.com/$repo/releases",
            'published' => is_string($data['published_at'] ?? null) ? $data['published_at'] : '',
            'checked'   => gmdate('c'),
        ];
        Fs::writeJson($this->checkFile(), $result);
        return $result;
    }

    /** Seconds between background checks (made while an admin has the admin open, see AdminApp). */
    public const AUTO_CHECK_EVERY = 86400;

    /** Whether the last check found a version this install doesn't have yet (stale after an update or a channel switch). */
    public function available(): bool
    {
        $last = $this->lastCheck();
        return $last !== null && !empty($last['newer']) && ($last['current'] ?? '') === App::VERSION
            && ($last['channel'] ?? 'stable') === $this->channel() && $this->blocked() === null;
    }

    /** Whether a background check is due: nobody tried in the last AUTO_CHECK_EVERY seconds, successful or not. */
    public function autoCheckDue(int $now): bool
    {
        if ($this->blocked() !== null) {
            return false;
        }
        $tried = is_file($this->attemptFile()) ? (int) filemtime($this->attemptFile()) : 0;
        return $now - $tried >= self::AUTO_CHECK_EVERY;
    }

    /** The background check: notes the attempt first (so failures don't retry on every page), then checks. */
    public function autoCheck(int $now): ?array
    {
        if (!$this->autoCheckDue($now)) {
            return null;
        }
        touch($this->attemptFile(), $now);
        try {
            return $this->check();
        } catch (\Throwable) {
            return null;   // offline, rate-limited by GitHub, …: try again tomorrow, or press the button
        }
    }

    /** @return array<string, mixed>|null the last check, if any */
    public function lastCheck(): ?array
    {
        return is_file($this->checkFile()) ? Fs::readJson($this->checkFile()) : null;
    }

    /** Downloads the release found by the last check and returns the zip's path in var/updates/. */
    public function download(): string
    {
        $this->noUnfinishedJob();
        $last = $this->lastCheck();
        $url = is_array($last) ? (string) ($last['url'] ?? '') : '';
        if (!$this->trustedUrl($url)) {
            throw new LouException('Check for updates first');
        }
        $res = $this->http->request('GET', $url, ['Accept' => 'application/octet-stream']);
        if ($res['status'] !== 200 || $res['body'] === '' || strlen($res['body']) > self::MAX_DOWNLOAD) {
            throw new LouException("Downloading the release failed (HTTP {$res['status']})");
        }
        $file = $this->app->varDir . '/updates/lou-' . preg_replace('/[^0-9A-Za-z.-]/', '', (string) $last['version']) . '.zip';
        Fs::write($file, $res['body']);
        return $file;
    }

    /**
     * Refuses while a publish or rebuild (Lou\Build\Job) is unfinished: a paused publish would keep waiting unseen
     * behind the update, and the rebuild the update needs can't run until it is continued or cancelled.
     */
    private function noUnfinishedJob(): void
    {
        if (($job = \Lou\Build\Job::active($this->app)) !== null) {
            throw \Lou\Build\Job::busy($job);
        }
    }

    /**
     * Verifies a release zip and swaps its code into this install.
     * @param bool $force also allow an older version (a main build counts as older than its release candidates,
     *                    so on the main channel main builds are always allowed)
     * @param bool $unsigned skip the signature check (only when unsignedAllowed() and the person confirmed)
     * @return array{from: string, to: string, signed: bool}
     */
    public function apply(string $zipFile, bool $force = false, bool $unsigned = false): array
    {
        if ($unsigned && !$this->unsignedAllowed()) {
            throw new LouException("Unsigned releases are not allowed on this install (set 'allow_unsigned_updates' => true in .env.php)");
        }
        if (($why = $this->blocked()) !== null) {
            throw new LouException($why);
        }
        $this->noUnfinishedJob();
        $dir = $this->app->varDir . '/updates/.unpacked-' . bin2hex(random_bytes(4));
        $release = Release::extract($zipFile, $dir, $unsigned ? false : $this->publicKey);
        try {
            if (version_compare(PHP_VERSION, (string) $release['php'], '<')) {
                throw new LouException("Lou {$release['version']} needs PHP {$release['php']} or newer, this is " . PHP_VERSION);
            }
            $mainBuild = self::isMainBuild((string) $release['version']) && $this->channel() === 'main';
            // main builds are ordered by build time: a replayed older (genuinely signed) build is a downgrade too
            if (!$force && $mainBuild && self::isMainBuild($this->version) && self::buildTime((string) $release['version']) < self::buildTime($this->version)) {
                throw new LouException("This zip is the main build {$release['version']}, older than the installed " . $this->version);
            }
            if (!$force && !$mainBuild && version_compare($release['version'], App::VERSION, '<')) {
                throw new LouException("This zip is Lou {$release['version']}, older than the installed " . App::VERSION);
            }
            (new Deployer("$dir/" . Release::DIR))->deploy($this->app->root);
        } finally {
            Fs::removeDir($dir);
            @rmdir(dirname($dir));
        }
        $result = ['from' => App::VERSION, 'to' => (string) $release['version'], 'signed' => (bool) $release['signed']];
        Fs::writeJson($this->app->varDir . '/updated.json', $result + ['at' => gmdate('c')]);
        return $result;
    }

    /** True when the live build was made by another Lou version than the code on disk (after an update). */
    public static function needsRebuild(App $app): bool
    {
        $live = $app->varDir . '/live.json';
        return is_file($live) && (Fs::readJson($live)['lou'] ?? null) !== App::VERSION;
    }

    private function attemptFile(): string
    {
        return $this->app->varDir . '/update-check.attempt';
    }

    private function checkFile(): string
    {
        return $this->app->varDir . '/update-check.json';
    }
}
