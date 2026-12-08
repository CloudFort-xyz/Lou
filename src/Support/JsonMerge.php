<?php

declare(strict_types=1);

namespace Lou\Support;

/**
 * Three-way merge of a JSON file, key by key: what changed on one side since the common version is kept, and only a
 * value both sides changed differently is a conflict. Two people who change different texts on the same page (or in
 * the same strings file) then don't clash at all.
 *
 * Objects merge per key, lists of the same length on all three sides per item (each card of a repeating list), and
 * anything else (a list that grew, shrank or was reordered, a value that changed type) as a whole.
 * A conflict's path is the dotted key path, e.g. "fields.hero.title" or "fields.cards.1.text".
 */
final class JsonMerge
{
    public const MINE = 'mine';
    public const THEIRS = 'theirs';

    /** Stands for "no such key" on a side. */
    private const ABSENT = "\0absent";

    /** @var list<array{path: string, base: mixed, theirs: mixed, mine: mixed}> */
    private array $conflicts = [];

    /** @param array<string, string> $choices conflict path => MINE | THEIRS */
    private function __construct(private readonly array $choices)
    {
    }

    /**
     * Merge $mine and $theirs, both changed from $base (file contents). Conflicts named in $choices take that side.
     * @param array<string, string> $choices conflict path => MINE | THEIRS
     * @return array{json: ?string, conflicts: list<array{path: string, base: mixed, theirs: mixed, mine: mixed}>}
     *         json: the merged file, or null when a conflict is left (or a side isn't valid JSON); conflicts: those left.
     *         Values in conflicts are decoded with objects as arrays, for showing them.
     */
    public static function merge(string $base, string $theirs, string $mine, array $choices = []): array
    {
        $decoded = [];
        foreach ([$base, $theirs, $mine] as $json) {
            $v = json_decode($json);
            if ($v === null && json_last_error() !== JSON_ERROR_NONE) {
                return ['json' => null, 'conflicts' => [['path' => '', 'base' => null, 'theirs' => null, 'mine' => null]]];
            }
            $decoded[] = $v;
        }
        $m = new self($choices);
        $merged = $m->value($decoded[0], $decoded[1], $decoded[2], '');
        if ($m->conflicts !== []) {
            return ['json' => null, 'conflicts' => $m->conflicts];
        }
        return ['json' => json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", 'conflicts' => []];
    }

    private function value(mixed $base, mixed $theirs, mixed $mine, string $path): mixed
    {
        if (self::same($mine, $base)) {
            return $theirs;
        }
        if (self::same($theirs, $base) || self::same($theirs, $mine)) {
            return $mine;
        }
        if ($base instanceof \stdClass && $theirs instanceof \stdClass && $mine instanceof \stdClass) {
            return $this->object($base, $theirs, $mine, $path);
        }
        if (is_array($base) && is_array($theirs) && is_array($mine) && count($base) === count($theirs) && count($base) === count($mine)) {
            $out = [];
            foreach (array_keys($mine) as $i) {
                $out[] = $this->value($base[$i], $theirs[$i], $mine[$i], self::join($path, (string) $i));
            }
            return $out;
        }
        $choice = $this->choices[$path] ?? null;
        if ($choice === self::MINE) {
            return $mine;
        }
        if ($choice === self::THEIRS) {
            return $theirs;
        }
        $this->conflicts[] = ['path' => $path, 'base' => self::plain($base), 'theirs' => self::plain($theirs), 'mine' => self::plain($mine)];
        return $mine;
    }

    private function object(\stdClass $base, \stdClass $theirs, \stdClass $mine, string $path): \stdClass
    {
        $b = get_object_vars($base);
        $t = get_object_vars($theirs);
        $m = get_object_vars($mine);
        $out = new \stdClass();
        // my key order first, then keys only they added (in their order)
        foreach (array_keys($m + $t + $b) as $key) {
            $key = (string) $key;
            $v = $this->value(array_key_exists($key, $b) ? $b[$key] : self::ABSENT, array_key_exists($key, $t) ? $t[$key] : self::ABSENT,
                array_key_exists($key, $m) ? $m[$key] : self::ABSENT, self::join($path, $key));
            if ($v !== self::ABSENT) {
                $out->{$key} = $v;
            }
        }
        return $out;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return $a === $b || ($a !== self::ABSENT && $b !== self::ABSENT && json_encode($a) === json_encode($b));
    }

    private static function join(string $path, string $key): string
    {
        return $path === '' ? $key : "$path.$key";
    }

    /** A value for showing (objects as arrays); null for "no such key". */
    private static function plain(mixed $v): mixed
    {
        return $v === self::ABSENT ? null : json_decode((string) json_encode($v), true);
    }
}
