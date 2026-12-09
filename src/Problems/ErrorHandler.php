<?php

declare(strict_types=1);

namespace Lou\Problems;

/**
 * Catches what PHP itself reports while an endpoint or the CLI runs, into the problem log: warnings, notices and
 * deprecations (not those silenced with @), and fatal errors such as running out of memory, which no catch block
 * sees. Uncaught exceptions are caught by each endpoint's own last catch, which calls ProblemLog::exception().
 *
 * On the web a warning is only logged, never shown (it could print a path into a page). In the CLI it is logged and
 * PHP still prints it as usual.
 */
final class ErrorHandler
{
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    private static ?string $root = null;
    private static string $source = 'lou';
    private static bool $shutdown = false;

    public static function install(string $root, string $source): void
    {
        self::$root = $root;
        self::$source = $source;
        set_error_handler(self::onError(...));
        if (!self::$shutdown) {
            self::$shutdown = true;
            register_shutdown_function(self::onShutdown(...));
        }
    }

    public static function onError(int $level, string $message, string $file, int $line): bool
    {
        if (!(error_reporting() & $level) || self::$root === null) {
            return false;   // silenced with @: nothing to note
        }
        $deprecated = (bool) ($level & (E_DEPRECATED | E_USER_DEPRECATED));
        (new ProblemLog(self::$root))->record($deprecated ? 'php-deprecated' : 'php-warning', self::$source,
            self::name($level) . ': ' . $message, [], self::callers(self::$root), ProblemLog::relative($file, self::$root) . ':' . $line);
        return PHP_SAPI !== 'cli';
    }

    public static function onShutdown(): void
    {
        $e = error_get_last();
        if ($e === null || !($e['type'] & self::FATAL) || self::$root === null) {
            return;
        }
        (new ProblemLog(self::$root))->record('php-error', self::$source, self::name($e['type']) . ': ' . $e['message'], [], '',
            ProblemLog::relative($e['file'], self::$root) . ':' . $e['line']);
    }

    /** The calls that led to a warning (files and functions only, no argument values). */
    private static function callers(string $root): string
    {
        $lines = [];
        foreach (array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 2, 20) as $i => $f) {
            $at = isset($f['file']) ? ProblemLog::relative((string) $f['file'], $root) . ':' . (int) ($f['line'] ?? 0) : '[internal]';
            $lines[] = "#$i $at " . (isset($f['class']) ? $f['class'] . ($f['type'] ?? '::') : '') . $f['function'] . '()';
        }
        return implode("\n", $lines);
    }

    private static function name(int $level): string
    {
        return match ($level) {
            E_WARNING, E_USER_WARNING, E_CORE_WARNING, E_COMPILE_WARNING => 'Warning',
            E_NOTICE, E_USER_NOTICE => 'Notice',
            E_DEPRECATED, E_USER_DEPRECATED => 'Deprecated',
            E_PARSE => 'Parse error',
            default => 'Fatal error',
        };
    }
}
