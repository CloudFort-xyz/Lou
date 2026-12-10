<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\LouException;
use Lou\Support\Fs;

/**
 * A plugin's plugin.json, read without running any of its code, so the admin can describe a plugin that is off.
 *
 *   {
 *     "id": "forms", "name": "Forms", "version": "1.0.0", "lou": ">=0.11 <1.0", "requires": [],
 *     "summary": "Contact and quote forms: email, a submissions inbox, spam protection.",
 *     "exposes": {"public_endpoints": ["submit"], "stores_visitor_data": true, "outside_services": ["SMTP server"]}
 *   }
 *
 * Official plugins live in plugins/<id>/ (namespace Lou\Plugin\<Name>\), local ones in local-plugins/<id>/ (namespace
 * LouLocal\<Name>\). Either way the folder holds plugin.json, Plugin.php (the class that registers what it adds) and src/.
 */
final class Manifest
{
    public const ID = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';
    public const VERSION = '/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/';

    /**
     * @param list<string> $requires
     * @param array<string, mixed> $exposes
     */
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $version,
        public readonly string $lou,
        public readonly array $requires,
        public readonly string $summary,
        public readonly array $exposes,
        public readonly string $dir,
        public readonly bool $official,
    ) {
    }

    public static function fromDir(string $dir, bool $official): self
    {
        $dir = rtrim($dir, '/');
        if (!is_file("$dir/plugin.json")) {
            throw new LouException('No plugin.json in ' . basename($dir));
        }
        $m = self::check(Fs::readJson("$dir/plugin.json"));
        if ($m['id'] !== basename($dir)) {
            throw new LouException("Plugin folder " . basename($dir) . " holds plugin '{$m['id']}': the folder must be named after its id");
        }
        if (!is_file("$dir/Plugin.php")) {
            throw new LouException("Plugin '{$m['id']}' has no Plugin.php");
        }
        return new self($m['id'], $m['name'], $m['version'], $m['lou'], $m['requires'], $m['summary'], $m['exposes'], $dir, $official);
    }

    /**
     * Validates a decoded plugin.json and returns it normalized.
     * @return array{id: string, name: string, version: string, lou: string, requires: list<string>, summary: string, exposes: array<string, mixed>}
     */
    public static function check(mixed $m): array
    {
        if (!is_array($m)) {
            throw new LouException('plugin.json must hold an object');
        }
        $id = (string) ($m['id'] ?? '');
        if (strlen($id) < 2 || strlen($id) > 40 || !preg_match(self::ID, $id)) {
            throw new LouException("Plugin id '$id' must be 2-40 lowercase letters, digits and single hyphens, starting with a letter");
        }
        $version = (string) ($m['version'] ?? '');
        if (!preg_match(self::VERSION, $version)) {
            throw new LouException("Plugin '$id' has no valid version (like 1.2.3)");
        }
        $lou = trim((string) ($m['lou'] ?? ''));
        Constraint::parse($lou);   // throws on nonsense
        $requires = array_values(array_map('strval', (array) ($m['requires'] ?? [])));
        foreach ($requires as $r) {
            if (!preg_match(self::ID, $r) || $r === $id) {
                throw new LouException("Plugin '$id' requires '$r', which is not a plugin id");
            }
        }
        $exposes = (array) ($m['exposes'] ?? []);
        return [
            'id'       => $id,
            'name'     => trim((string) ($m['name'] ?? $id)) ?: $id,
            'version'  => $version,
            'lou'      => $lou,
            'requires' => $requires,
            'summary'  => trim((string) ($m['summary'] ?? '')),
            'exposes'  => [
                'public_endpoints'    => array_values(array_map('strval', (array) ($exposes['public_endpoints'] ?? []))),
                'stores_visitor_data' => (bool) ($exposes['stores_visitor_data'] ?? false),
                'outside_services'    => array_values(array_map('strval', (array) ($exposes['outside_services'] ?? []))),
            ],
        ];
    }

    /** "form-uploads" → "FormUploads". */
    public static function studly(string $id): string
    {
        return str_replace(' ', '', ucwords(str_replace('-', ' ', $id)));
    }

    /** The PHP namespace the plugin's classes live in (no trailing backslash). */
    public function namespace(): string
    {
        return ($this->official ? 'Lou\\Plugin\\' : 'LouLocal\\') . self::studly($this->id);
    }

    public function className(): string
    {
        return $this->namespace() . '\\Plugin';
    }

    /** Whether this plugin says it works with that Lou version. */
    public function fitsLou(string $louVersion): bool
    {
        return Constraint::matches($this->lou, $louVersion);
    }

    /** @return array<string, mixed> for JSON (the admin, the CLI, describe_site) */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'version' => $this->version, 'lou' => $this->lou,
            'requires' => $this->requires, 'summary' => $this->summary, 'exposes' => $this->exposes, 'official' => $this->official];
    }
}
