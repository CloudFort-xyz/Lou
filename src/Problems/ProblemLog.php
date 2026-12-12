<?php

declare(strict_types=1);

namespace Lou\Problems;

use Lou\App;
use Lou\Support\Fs;

/**
 * The problem log: what went wrong on this install, for the admin's Site health page (SPEC 8.5).
 *
 * Three files in var/logs/ (never in backups, never served):
 *  - error.log: one plain line per problem, for reading over SSH or FTP. It moves to error.log.1 at 1 MB, and the
 *    oldest of the 5 kept files is deleted.
 *  - problems.json: the same problems grouped, one entry per kind of problem (its code, where, Lou's message without
 *    numbers and quoted values, and the file and line), with how often and when it happened, whether someone has
 *    seen it and whether it was reported. At most MAX_GROUPS; ones not seen again for KEEP_DAYS are dropped.
 *  - summary.json: how many groups are new and unreported, so every admin page can show the badge without reading
 *    the groups.
 *
 * Everything that goes in is redacted first (Redact). record() never throws and never stops what was running: a
 * problem log that fails only loses the line. The same problem is noted once per PHP process, so a warning inside a
 * loop costs one write.
 */
final class ProblemLog
{
    /** Each code, the kind it is (error, warning or assistant) and the sentence the Site health page says it with. */
    public const CODES = [
        'php-error'          => 'error',
        'php-warning'        => 'warning',
        'php-deprecated'     => 'warning',
        'form-failed'        => 'error',
        'form-action-failed' => 'warning',
        'email-not-sent'     => 'warning',
        'preview-failed'     => 'error',
        'access-refused'     => 'warning',
        'captcha-failed'     => 'warning',
        'report-failed'      => 'warning',
        'mcp-unknown-tool'   => 'assistant',
        'mcp-tool-off'       => 'assistant',
        'mcp-refused'        => 'assistant',
        'mcp-bad-arguments'  => 'assistant',
        'mcp-rate-limit'     => 'assistant',
        'assistant-report'   => 'assistant',
    ];

    /** The plain sentence for each code ({vars} from the problem). The admin translates them (lang/hu.php). */
    public const SAY = [
        'php-error'          => 'Something went wrong and Lou could not finish a request.',
        'php-warning'        => 'PHP warned about something in Lou or in the site’s templates.',
        'php-deprecated'     => 'Lou uses something that a future PHP version will remove.',
        'form-failed'        => 'A message sent with the form {form} could not be saved.',
        'form-action-failed' => 'A message from the form {form} was saved, but one of its steps failed ({action}).',
        'email-not-sent'     => 'An email could not be sent.',
        'preview-failed'     => 'A preview could not be rebuilt.',
        'access-refused'     => 'Cloudflare Access turned someone away from the admin address.',
        'captcha-failed'     => 'The login’s security check could not be verified.',
        'report-failed'      => 'The problem report email could not be sent.',
        'mcp-unknown-tool'   => 'An assistant tried to use a tool Lou doesn’t have: {tool}.',
        'mcp-tool-off'       => 'An assistant tried to use {tool}, which is switched off for assistants.',
        'mcp-refused'        => 'Lou refused an assistant’s request ({tool}).',
        'mcp-bad-arguments'  => 'An assistant sent a request Lou could not read ({tool}).',
        'mcp-rate-limit'     => 'An assistant made too many requests and had to wait.',
        'assistant-report'   => 'An assistant could not finish a task and left a note.',
    ];

    /** What to do about each code, in plain words. */
    public const HINT = [
        'php-error'          => 'If it keeps happening, report it (below) or send the technical details to whoever looks after the site.',
        'php-warning'        => 'Usually harmless. If it keeps happening, send the technical details to whoever looks after the site.',
        'php-deprecated'     => 'Nothing to do now. Updating Lou usually fixes it before it matters.',
        'form-failed'        => 'Visitors saw an error. Check Settings → Email, then send a test message with the form.',
        'form-action-failed' => 'The message is in Forms. Check the settings of the step that failed, for example Settings → Email.',
        'email-not-sent'     => 'Check Settings → Email and send a test email.',
        'preview-failed'     => 'Open the editor again. If the preview stays old, the technical details say why.',
        'access-refused'     => 'If that was you, check the Cloudflare Access settings on Settings → Security.',
        'captcha-failed'     => 'Check the keys on Settings → Spam protection.',
        'report-failed'      => 'Check Settings → Email and the address under Reporting on this page.',
        'mcp-unknown-tool'   => 'Lou may be missing something the assistant needed. Worth reporting.',
        'mcp-tool-off'       => 'If the assistant should be able to do this, turn the tool’s group on in Settings → MCP.',
        'mcp-refused'        => 'Often the assistant fixes its request and tries again. If it keeps happening, Lou may be missing a way to do it.',
        'mcp-bad-arguments'  => 'The assistant’s app sends requests in an unusual shape. Worth reporting with the technical details.',
        'mcp-rate-limit'     => 'Nothing to do: the assistant can go on after a few minutes.',
        'assistant-report'   => 'Read the note. Lou may be missing a feature, or the site may need a change.',
    ];

    public const MAX_GROUPS = 300;
    public const KEEP_DAYS = 90;
    public const ROTATE_BYTES = 1048576;
    public const KEEP_FILES = 5;

    /** @var array<string, true> fingerprints already noted by this PHP process */
    private static array $noted = [];

    public function __construct(
        private readonly string $root,
        private readonly ?int $now = null,
    ) {
    }

    public static function for(App $app): self
    {
        return new self($app->root);
    }

    public function dir(): string
    {
        return rtrim($this->root, '/') . '/var/logs';
    }

    /**
     * Note a problem. Never throws.
     * @param string $code one of CODES
     * @param string $source where it happened: admin, forms, mcp, oauth, bar, maintenance, cli…
     * @param string $message Lou's own short description (redacted here)
     * @param array<string, string> $vars short values for the sentence, such as the tool name (redacted here)
     * @param string $detail technical details, such as the stack trace (redacted here)
     * @param string $where the file and line, relative to the install (part of what makes problems "the same")
     */
    public function record(string $code, string $source, string $message, array $vars = [], string $detail = '', string $where = ''): void
    {
        try {
            $this->write($code, $source, $message, $vars, $detail, $where);
        } catch (\Throwable) {
            // the log must never be the reason a request fails
        }
    }

    /** Note an exception that stopped a request (an endpoint's last catch). Never throws. */
    public function exception(string $source, \Throwable $e, string $code = 'php-error'): void
    {
        $this->record($code, $source, get_class($e) . ': ' . $e->getMessage(), [], self::trace($e, $this->root),
            self::relative($e->getFile(), $this->root) . ':' . $e->getLine());
    }

    private function write(string $code, string $source, string $message, array $vars, string $detail, string $where): void
    {
        $kind = self::CODES[$code] ?? 'error';
        $message = Redact::text($message, $this->root, 1000);
        $detail = Redact::text($detail, $this->root);
        $where = Redact::line(Redact::text($where, $this->root), 300);
        $source = (string) preg_replace('/[^a-z0-9-]/', '', strtolower($source)) ?: 'lou';
        $clean = [];
        foreach (array_slice($vars, 0, 6, true) as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z]{1,20}$/', $k)) {
                $clean[$k] = Redact::line(Redact::text((string) $v, $this->root), $k === 'note' ? 1000 : 200);
            }
        }
        $id = substr(hash('sha256', implode("\0", [$code, $source, self::normalise($message), self::groupBy($code, $clean), $where])), 0, 16);
        if (isset(self::$noted[$this->root . '|' . $id])) {
            return;
        }
        self::$noted[$this->root . '|' . $id] = true;

        $now = $this->time();
        $dir = $this->dir();
        Fs::ensureDir($dir);
        $lock = fopen("$dir/problems.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return;
        }
        try {
            $this->appendLine("$dir/error.log", gmdate('c', $now) . " [$kind] $source $code: " . str_replace("\n", ' ', $message)
                . ($clean ? ' ' . json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '') . ($where !== '' ? " @ $where" : '') . "\n");
            $data = $this->load();
            $g = $data['groups'][$id] ?? null;
            $fresh = $g === null || !empty($g['seen']);
            $data['groups'][$id] = [
                'id'       => $id,
                'code'     => $code,
                'kind'     => $kind,
                'source'   => $source,
                'message'  => $message,
                'vars'     => $clean,
                'tools'    => self::addTool((array) ($g['tools'] ?? []), $clean['tool'] ?? ''),
                'detail'   => $detail,
                'where'    => $where,
                'count'    => (int) ($g['count'] ?? 0) + 1,
                'first'    => (int) ($g['first'] ?? $now),
                'last'     => $now,
                'version'  => App::VERSION,
                'seen'     => false,
                // a new problem, or one that came back after someone saw it, goes into the next report
                'reported' => $fresh ? false : (bool) ($g['reported'] ?? false),
            ];
            $this->save($data);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        Reporter::soon($this->root);
    }

    /**
     * The groups, newest first.
     * @param ?string $kind only this kind (error, warning, assistant)
     * @return list<array<string, mixed>>
     */
    public function groups(?string $kind = null): array
    {
        $groups = array_values($this->load()['groups']);
        if ($kind !== null) {
            $groups = array_values(array_filter($groups, static fn (array $g): bool => $g['kind'] === $kind));
        }
        usort($groups, static fn (array $a, array $b): int => $b['last'] <=> $a['last']);
        return $groups;
    }

    /** @return array<string, mixed>|null */
    public function group(string $id): ?array
    {
        return $this->load()['groups'][$id] ?? null;
    }

    /** How many groups nobody has marked as seen yet (the badge), from summary.json. */
    public function newCount(): int
    {
        $file = $this->dir() . '/summary.json';
        if (!is_file($file)) {
            return 0;
        }
        $s = json_decode((string) @file_get_contents($file), true);
        return is_array($s) ? (int) ($s['new'] ?? 0) : 0;
    }

    /** @return array{new: int, unreported: int, reported_at: int} */
    public function summary(): array
    {
        $file = $this->dir() . '/summary.json';
        $s = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $s = is_array($s) ? $s : [];
        return ['new' => (int) ($s['new'] ?? 0), 'unreported' => (int) ($s['unreported'] ?? 0), 'reported_at' => (int) ($s['reported_at'] ?? 0)];
    }

    /** Mark every group (or only these) as seen: the badge goes away until something new happens. */
    public function markSeen(?array $ids = null): int
    {
        return $this->change(static function (array $data) use ($ids): array {
            $n = 0;
            foreach ($data['groups'] as $id => $g) {
                if (empty($g['seen']) && ($ids === null || in_array($id, $ids, true))) {
                    $data['groups'][$id]['seen'] = true;
                    $n++;
                }
            }
            return [$data, $n];
        });
    }

    /** Forget one problem (a group); it comes back as new if it happens again. @return bool whether it was there */
    public function delete(string $id): bool
    {
        return $this->change(static function (array $data) use ($id): array {
            $there = isset($data['groups'][$id]);
            unset($data['groups'][$id]);
            return [$data, (int) $there];
        }) === 1;
    }

    /** Forget every problem (the grouped list and error.log with its older files). */
    public function clear(): int
    {
        $n = $this->change(static fn (array $data): array => [['groups' => [], 'reported_at' => $data['reported_at']], count($data['groups'])]);
        foreach (glob($this->dir() . '/error.log*') ?: [] as $f) {
            @unlink($f);
        }
        return $n;
    }

    /**
     * The groups the next report email holds: not reported yet, and of the kinds asked for.
     * @param list<string> $kinds
     * @return list<array<string, mixed>>
     */
    public function unreported(array $kinds): array
    {
        return array_values(array_filter($this->groups(), static fn (array $g): bool => empty($g['reported']) && in_array($g['kind'], $kinds, true)));
    }

    /** After a report: these groups are reported, and when. */
    public function markReported(array $ids, int $at): void
    {
        $this->change(static function (array $data) use ($ids, $at): array {
            foreach ($ids as $id) {
                if (isset($data['groups'][$id])) {
                    $data['groups'][$id]['reported'] = true;
                }
            }
            $data['reported_at'] = $at;
            return [$data, 0];
        });
    }

    /** @param callable(array): array{0: array, 1: int} $fn */
    private function change(callable $fn): int
    {
        $dir = $this->dir();
        if (!is_file("$dir/problems.json") && !is_dir($dir)) {
            return 0;
        }
        Fs::ensureDir($dir);
        $lock = fopen("$dir/problems.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return 0;
        }
        try {
            [$data, $n] = $fn($this->load());
            $this->save($data);
            return $n;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{groups: array<string, array<string, mixed>>, reported_at: int} */
    private function load(): array
    {
        $file = $this->dir() . '/problems.json';
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $groups = is_array($data['groups'] ?? null) ? array_filter($data['groups'], static fn ($g): bool => is_array($g) && isset($g['id'], $g['code'], $g['kind'], $g['last'])) : [];
        return ['groups' => self::mergeRateLimits($groups), 'reported_at' => (int) ($data['reported_at'] ?? 0)];
    }

    /**
     * Rate limits noted by Lou 0.11 and older were grouped by tool, so one assistant could have several identical
     * entries. Fold them into the one entry per assistant that write() now uses.
     * @param array<string, array<string, mixed>> $groups
     * @return array<string, array<string, mixed>>
     */
    private static function mergeRateLimits(array $groups): array
    {
        $out = [];
        foreach ($groups as $key => $g) {
            if ($g['code'] !== 'mcp-rate-limit') {
                $out[$key] = $g;
                continue;
            }
            $vars = array_map('strval', (array) ($g['vars'] ?? []));
            $id = substr(hash('sha256', implode("\0", ['mcp-rate-limit', (string) ($g['source'] ?? ''), self::normalise((string) ($g['message'] ?? '')), self::groupBy('mcp-rate-limit', $vars), (string) ($g['where'] ?? '')])), 0, 16);
            $tools = (array) ($g['tools'] ?? (isset($vars['tool']) ? [$vars['tool']] : []));
            $have = $out[$id] ?? null;
            if ($have === null) {
                $out[$id] = ['id' => $id, 'tools' => []] + $g;
                foreach ($tools as $t) {
                    $out[$id]['tools'] = self::addTool($out[$id]['tools'], (string) $t);
                }
                continue;
            }
            $newer = (int) $g['last'] > (int) $have['last'] ? $g : $have;
            $merged = $newer;
            $merged['id'] = $id;
            $merged['count'] = (int) ($have['count'] ?? 0) + (int) ($g['count'] ?? 0);
            $merged['first'] = min((int) ($have['first'] ?? $have['last']), (int) ($g['first'] ?? $g['last']));
            $merged['seen'] = !empty($have['seen']) && !empty($g['seen']);
            $merged['reported'] = !empty($have['reported']) && !empty($g['reported']);
            $merged['tools'] = $have['tools'];
            foreach ($tools as $t) {
                $merged['tools'] = self::addTool($merged['tools'], (string) $t);
            }
            $out[$id] = $merged;
        }
        return $out;
    }

    private function save(array $data): void
    {
        // drop what was not seen again for KEEP_DAYS, then the oldest beyond MAX_GROUPS
        $cut = $this->time() - self::KEEP_DAYS * 86400;
        $groups = array_filter($data['groups'], static fn (array $g): bool => (int) $g['last'] >= $cut);
        if (count($groups) > self::MAX_GROUPS) {
            uasort($groups, static fn (array $a, array $b): int => $b['last'] <=> $a['last']);
            $groups = array_slice($groups, 0, self::MAX_GROUPS, true);
        }
        $data['groups'] = $groups;
        $dir = $this->dir();
        Fs::writeJson("$dir/problems.json", $data);
        Fs::writeJson("$dir/summary.json", [
            'new'         => count(array_filter($groups, static fn (array $g): bool => empty($g['seen']))),
            'unreported'  => count(array_filter($groups, static fn (array $g): bool => empty($g['reported']))),
            'reported_at' => (int) $data['reported_at'],
        ]);
    }

    private function appendLine(string $file, string $line): void
    {
        clearstatcache(true, $file);
        if (is_file($file) && (int) filesize($file) + strlen($line) > self::ROTATE_BYTES) {
            @unlink($file . '.' . self::KEEP_FILES);
            for ($i = self::KEEP_FILES - 1; $i >= 1; $i--) {
                if (is_file("$file.$i")) {
                    @rename("$file.$i", "$file." . ($i + 1));
                }
            }
            @rename($file, "$file.1");
        }
        @file_put_contents($file, $line, FILE_APPEND);
    }

    /**
     * What else, besides the code and the message, makes two problems "the same". Usually the tool an assistant
     * called, so each refused tool is its own entry. A rate limit counts every call of one assistant, whatever the
     * tool, so it is one entry per assistant: grouping it by tool made identical-looking entries, one per tool that
     * happened to hit the limit (the tools are listed in the technical details instead).
     * @param array<string, string> $vars
     */
    private static function groupBy(string $code, array $vars): string
    {
        return $code === 'mcp-rate-limit' ? 'who:' . ($vars['who'] ?? '') : ($vars['tool'] ?? '');
    }

    /**
     * The tools a group was noted for, the latest last, at most 10.
     * @param array<mixed> $tools
     * @return list<string>
     */
    private static function addTool(array $tools, string $tool): array
    {
        $tools = array_values(array_filter(array_map('strval', $tools), static fn (string $t): bool => $t !== '' && $t !== $tool));
        if ($tool !== '') {
            $tools[] = $tool;
        }
        return array_slice($tools, -10);
    }

    /** Lou's message without what changes from one time to the next (numbers, quoted values), to group by. */
    public static function normalise(string $message): string
    {
        return (string) preg_replace(['/\'[^\']*\'|"[^"]*"|‘[^’]*’|“[^”]*”/u', '/\d+/'], ['…', '#'], $message);
    }

    /** A stack trace with files relative to the install and no argument values (they may hold personal data). */
    public static function trace(\Throwable $e, string $root): string
    {
        $lines = [];
        foreach (array_slice($e->getTrace(), 0, 25) as $i => $f) {
            $at = isset($f['file']) ? self::relative((string) $f['file'], $root) . ':' . (int) ($f['line'] ?? 0) : '[internal]';
            $fn = (isset($f['class']) ? $f['class'] . ($f['type'] ?? '::') : '') . ($f['function'] ?? '') . '()';
            $lines[] = "#$i $at $fn";
        }
        $out = get_class($e) . ': ' . $e->getMessage() . "\n  at " . self::relative($e->getFile(), $root) . ':' . $e->getLine() . "\n" . implode("\n", $lines);
        if (($prev = $e->getPrevious()) !== null) {
            $out .= "\nCaused by " . get_class($prev) . ': ' . $prev->getMessage() . ' at ' . self::relative($prev->getFile(), $root) . ':' . $prev->getLine();
        }
        return $out;
    }

    /** A path relative to the install folder (or to Lou's own folder), else only its last two parts. */
    public static function relative(string $file, string $root): string
    {
        foreach ([rtrim($root, '/'), dirname(__DIR__, 2)] as $base) {
            if ($base !== '' && str_starts_with($file, $base . '/')) {
                return substr($file, strlen($base) + 1);
            }
        }
        $parts = explode('/', str_replace('\\', '/', $file));
        return implode('/', array_slice($parts, -2));
    }

    private function time(): int
    {
        return $this->now ?? time();
    }

    /** For tests: forget which problems this process has noted, so the same one can be noted again. */
    public static function resetNoted(): void
    {
        self::$noted = [];
    }
}
