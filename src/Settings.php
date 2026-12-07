<?php

declare(strict_types=1);

namespace Lou;

use Lou\Support\Fs;

/**
 * Changes to var/settings.json, the settings of this server (see App::SETTINGS; App::settings() reads them).
 *
 * Every change goes through update(), which holds a lock (var/settings.json.lock) while it reads, changes and
 * writes the file. So two people saving different settings at the same moment can't undo each other's change,
 * and Fs::write replaces the file in one step, so nobody ever reads half of it. Keys this version of Lou doesn't
 * know are kept as they are.
 */
final class Settings
{
    public static function file(App $app): string
    {
        return $app->varDir . '/settings.json';
    }

    /**
     * The whole file, unknown keys included; [] when there is none yet.
     * @return array<string, mixed>
     * @throws LouException when the file is not valid JSON (someone edited it by hand): better than overwriting it
     */
    public static function read(App $app): array
    {
        $file = self::file($app);
        return is_file($file) ? Fs::readJson($file) : [];
    }

    /**
     * Change the settings: $change gets the current ones and returns the new ones (it may throw to change nothing).
     * $then runs after the file is written, only if something changed, usually a rebuild that needs the new
     * settings. When it throws, the keys that changed get their old values back and the exception goes on.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @param ?callable(): void $then
     * @return bool whether anything changed
     */
    public static function update(App $app, callable $change, ?callable $then = null): bool
    {
        [$before, $after] = self::locked($app, static function (array $current) use ($change): array {
            return $change($current);
        });
        if ($before === $after) {
            return false;
        }
        if ($then !== null) {
            try {
                $then();
            } catch (\Throwable $e) {
                // put back only what this change touched, so a change someone else saved meanwhile stays
                self::locked($app, static function (array $current) use ($before, $after): array {
                    foreach (array_keys($before + $after) as $key) {
                        if (($before[$key] ?? null) === ($after[$key] ?? null) && array_key_exists($key, $before) === array_key_exists($key, $after)) {
                            continue;
                        }
                        if (array_key_exists($key, $before)) {
                            $current[$key] = $before[$key];
                        } else {
                            unset($current[$key]);
                        }
                    }
                    return $current;
                });
                throw $e;
            }
        }
        return true;
    }

    /**
     * Set one setting (null removes it). See update() for $then.
     * @param ?callable(): void $then
     */
    public static function put(App $app, string $key, mixed $value, ?callable $then = null): bool
    {
        return self::update($app, static function (array $s) use ($key, $value): array {
            if ($value === null) {
                unset($s[$key]);
            } else {
                $s[$key] = $value;
            }
            return $s;
        }, $then);
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $fn
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the settings before and after
     */
    private static function locked(App $app, callable $fn): array
    {
        $file = self::file($app);
        Fs::ensureDir(dirname($file));
        $h = fopen($file . '.lock', 'c');
        if ($h === false || !flock($h, LOCK_EX)) {
            throw new LouException('Cannot lock settings.json');
        }
        try {
            $before = self::read($app);
            $after = $fn($before);
            if ($after !== $before) {
                Fs::writeJson($file, $after);
            }
            return [$before, $after];
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}
