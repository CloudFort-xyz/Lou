<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\LouException;

/**
 * Version ranges in plugin.json's "lou": comparisons joined by spaces, all of which must hold, e.g. ">=0.11 <1.0".
 * Operators: >=, >, <=, <, = (or none, meaning =). An empty range matches every version. Pre-release and main build
 * suffixes are ignored, so 0.11.0-main.20261210 counts as 0.11.0.
 */
final class Constraint
{
    /** @return list<array{0: string, 1: string}> [operator, version] */
    public static function parse(string $range): array
    {
        $out = [];
        foreach (preg_split('/\s+/', trim($range), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (!preg_match('/^(>=|<=|>|<|=)?(\d+(?:\.\d+){0,2})$/', $part, $m)) {
                throw new LouException("'$range' is not a version range like >=0.11 <1.0");
            }
            $out[] = [$m[1] !== '' ? $m[1] : '=', self::full($m[2])];
        }
        return $out;
    }

    public static function matches(string $range, string $version): bool
    {
        $v = self::full((string) preg_replace('/-.*$/', '', $version));
        foreach (self::parse($range) as [$op, $want]) {
            if (!version_compare($v, $want, $op === '=' ? '==' : $op)) {
                return false;
            }
        }
        return true;
    }

    /** "0.11" → "0.11.0" */
    private static function full(string $v): string
    {
        $parts = explode('.', $v);
        while (count($parts) < 3) {
            $parts[] = '0';
        }
        return implode('.', array_slice($parts, 0, 3));
    }
}
