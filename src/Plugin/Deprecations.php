<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\App;
use Lou\Support\Fs;

/**
 * Templates that still use template helpers which moved into a plugin ($v->formFields() → $v->forms->fields()).
 * They keep working for now; the build warns, and Site health and Review show where, with a prompt for an assistant.
 */
final class Deprecations
{
    /** Old name => new call, for the messages. */
    public const HELPERS = [
        'formAttrs'  => '$v->forms->attrs',
        'formFields' => '$v->forms->fields',
        'captcha'    => '$v->forms->captcha',
    ];

    /**
     * @return list<array{file: string, line: int, old: string, new: string}> file is relative to site/
     */
    public static function find(App $app, ?string $siteDir = null): array
    {
        $dir = ($siteDir ?? $app->siteDir) . '/templates';
        $out = [];
        $pattern = '/\$v->(' . implode('|', array_keys(self::HELPERS)) . ')\s*\(/';
        foreach (is_dir($dir) ? Fs::files($dir) : [] as $rel) {
            if (!str_ends_with($rel, '.php')) {
                continue;
            }
            foreach (preg_split('/\R/', (string) file_get_contents("$dir/$rel")) ?: [] as $i => $line) {
                if (preg_match_all($pattern, $line, $m)) {
                    foreach ($m[1] as $old) {
                        $out[] = ['file' => "templates/$rel", 'line' => $i + 1, 'old' => "\$v->$old()", 'new' => self::HELPERS[$old] . '()'];
                    }
                }
            }
        }
        return $out;
    }

    /** One line for the build's warnings, or none. @param list<array{file: string, line: int, old: string, new: string}> $found */
    public static function warning(array $found): ?string
    {
        if (!$found) {
            return null;
        }
        $where = array_values(array_unique(array_map(static fn (array $f): string => "{$f['file']}:{$f['line']}", $found)));
        $pairs = array_values(array_unique(array_map(static fn (array $f): string => "{$f['old']} → {$f['new']}", $found)));
        return 'Deprecated template helpers in ' . implode(', ', array_slice($where, 0, 8)) . (count($where) > 8 ? ' …' : '')
            . ': use ' . implode(', ', $pairs) . '. The old names still work, but will be removed in a later version.';
    }

    /** A prompt to paste into an AI assistant connected to the site. @param list<array{file: string, line: int, old: string, new: string}> $found */
    public static function prompt(array $found): string
    {
        $files = array_values(array_unique(array_column($found, 'file')));
        return "Lou moved forms into the Forms plugin, and the old form helpers in this site's templates are deprecated.\n"
            . "In " . implode(', ', $files) . ", replace \$v->formAttrs( with \$v->forms->attrs(, \$v->formFields( with \$v->forms->fields( "
            . "and \$v->captcha( with \$v->forms->captcha( (same arguments). Change nothing else. "
            . "Then build a preview, check that the forms still look and work the same, and submit the change for review.";
    }
}
