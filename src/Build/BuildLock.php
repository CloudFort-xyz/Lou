<?php

declare(strict_types=1);

namespace Lou\Build;

use Lou\App;
use Lou\LouException;
use Lou\Support\Fs;

/**
 * One build at a time per install: live builds, preview builds and a rollback all write into the output folder
 * (a publish moves the previews folder into the new build), so two at once could lose files or swap twice.
 *
 * An flock() on var/build.lock. Re-entrant within one process, so a publish that builds the live site and then
 * previews holds it once. A request that can't get it within $wait seconds is told to try again; the CLI waits longer.
 * The lock goes away with the process, so a crashed build never leaves it behind.
 */
final class BuildLock
{
    /** @var array<string, array{0: resource, 1: int}> lock file => [handle, depth] */
    private static array $held = [];

    /**
     * Run $fn while holding the build lock.
     * @template T
     * @param callable(): T $fn
     * @param ?int $wait seconds to wait for another build; null = 600 in the CLI, 20 on the web
     * @return T
     */
    public static function run(App $app, callable $fn, ?int $wait = null): mixed
    {
        $file = $app->varDir . '/build.lock';
        if (isset(self::$held[$file])) {
            self::$held[$file][1]++;
            try {
                return $fn();
            } finally {
                self::$held[$file][1]--;
            }
        }
        Fs::ensureDir($app->varDir);
        $h = fopen($file, 'c');
        if ($h === false) {
            throw new LouException("Cannot open the build lock $file");
        }
        $wait ??= PHP_SAPI === 'cli' ? 600 : 20;
        $until = microtime(true) + $wait;
        while (!flock($h, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $until) {
                fclose($h);
                throw new LouException('Another publish or rebuild is running. Try again in a moment.');
            }
            usleep(100_000);
        }
        self::$held[$file] = [$h, 1];
        try {
            return $fn();
        } finally {
            unset(self::$held[$file]);
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /** Whether this process holds the lock (tests). */
    public static function held(App $app): bool
    {
        return isset(self::$held[$app->varDir . '/build.lock']);
    }
}
