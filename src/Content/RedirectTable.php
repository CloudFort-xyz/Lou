<?php

declare(strict_types=1);

namespace Lou\Content;

use Lou\Build\Redirects;
use Lou\LouException;
use Lou\Support\Str;

/**
 * Redirects as a table, for the Redirects page's export and import (CSV or .xlsx).
 *
 * Columns: From (old address), To (new address), Status (301 if empty; 302, 307, 308; 410 = gone, no To).
 * Export adds a Note column (automatic entries), which import ignores. A To that is the address of a page on this
 * site is stored as that page's id, so the redirect follows the page if it is renamed later.
 *
 * Import never writes anything itself: plan() says what would change (new, changed, unchanged, removed, problems)
 * and returns the resulting entries, which the admin saves after the person has seen the preview.
 */
final class RedirectTable
{
    public const STATUSES = [301, 302, 307, 308, 410];
    public const MAX_ROWS = 5000;

    private const HEADERS = [
        'from'   => ['from', 'source', 'old', 'oldurl', 'oldaddress', 'oldpath', 'fromurl', 'frompath', 'redirectfrom', 'url', 'honnan', 'regi', 'regicim', 'forras'],
        'to'     => ['to', 'target', 'destination', 'new', 'newurl', 'newaddress', 'topath', 'tourl', 'redirectto', 'hova', 'uj', 'ujcim', 'cel'],
        'status' => ['status', 'code', 'statuscode', 'httpstatus', 'type', 'statusz', 'kod', 'tipus'],
    ];

    /** @var array<string, array{page: string, lang: string, path: string, title: string}> normalised path => page */
    private array $pages = [];
    /** @var array<string, true> normalised paths of every built page, special ones included */
    private array $live = [];
    /** @var array<string, array{page: string, lang: string, path: string, title: string}> "id|lang" => page */
    private array $byId = [];

    public function __construct(
        private readonly Site $site,
        private readonly string $siteUrl,
        private readonly string $endpoint,
        private readonly ?\Closure $tr = null,
    ) {
        foreach ($site->allPages() as $p) {
            $path = $site->path($p->id, $p->lang);
            $this->live[self::key($path)] = true;
            if (!$p->isSpecial()) {
                $info = ['page' => $p->id, 'lang' => $p->lang, 'path' => $path, 'title' => $p->title];
                $this->pages[self::key($path)] = $info;
                $this->byId["{$p->id}|{$p->lang}"] = $info;
            }
        }
    }

    // ---------------------------------------------------------------- export

    /**
     * @param list<array<string, mixed>> $entries site/redirects.json
     * @return list<list<string>> header row first
     */
    public function export(array $entries): array
    {
        $rows = [['From', 'To', 'Status', 'Note']];
        foreach ($entries as $e) {
            $status = (int) ($e['status'] ?? 301);
            $to = $e['to'] ?? '';
            if ($status === 410) {
                $to = '';
            } elseif (is_array($to)) {
                $to = $this->byId[($to['page'] ?? '') . '|' . ($to['lang'] ?? '')]['path'] ?? '';
            }
            $note = match ($e['auto'] ?? '') {
                'moved' => 'Automatic: the page was renamed or moved',
                'gone'  => 'Automatic: the page was removed',
                default => '',
            };
            $rows[] = [(string) ($e['from'] ?? ''), (string) $to, (string) $status, $note];
        }
        return $rows;
    }

    // ---------------------------------------------------------------- import

    /**
     * The rows of an uploaded sheet as [row number, from, to, status], recognising a header row by its names
     * (From/To/Status and common alternatives) or, without one, taking the first three columns.
     * @param list<list<string>> $sheet
     * @return list<array{row: int, from: string, to: string, status: string}>
     */
    public static function cells(array $sheet, ?\Closure $tr = null): array
    {
        $cols = ['from' => 0, 'to' => 1, 'status' => 2];
        $first = 0;
        if ($sheet) {
            $found = [];
            foreach ($sheet[0] as $i => $name) {
                $norm = str_replace('-', '', Str::slug((string) $name, ''));
                foreach (self::HEADERS as $col => $aliases) {
                    if (!isset($found[$col]) && in_array($norm, $aliases, true)) {
                        $found[$col] = $i;
                    }
                }
            }
            $start = (string) ($sheet[0][0] ?? '');
            if (isset($found['from']) || isset($found['to'])) {
                $cols = $found + $cols;
                $first = 1;
            } elseif (!preg_match('#^(/|https?://)#i', $start)) {
                $first = 1; // a header in another language: the columns stay A, B, C
            }
        }
        if (count($sheet) - $first > self::MAX_ROWS) {
            throw new LouException(self::say($tr, 'The file has more than {n} rows.', ['n' => self::MAX_ROWS]));
        }
        $out = [];
        for ($i = $first, $n = count($sheet); $i < $n; $i++) {
            $r = $sheet[$i];
            $out[] = ['row' => $i + 1, 'from' => (string) ($r[$cols['from']] ?? ''), 'to' => (string) ($r[$cols['to']] ?? ''),
                'status' => (string) ($r[$cols['status']] ?? '')];
        }
        return $out;
    }

    /**
     * What importing the rows would do.
     * @param list<array{row: int, from: string, to: string, status: string}> $cells
     * @param list<array<string, mixed>> $entries the current site/redirects.json
     * @param bool $replace the file becomes the whole list (else: add to and update the current list)
     * @param bool $keepExisting an address that already redirects keeps its current target
     * @return array{rows: list<array>, removed: list<array>, entries: list<array>, counts: array<string, int>, changes: int}
     */
    public function plan(array $cells, array $entries, bool $replace, bool $keepExisting): array
    {
        $current = [];
        foreach ($entries as $e) {
            $current[self::key((string) $e['from'])] = $e;
        }

        // 1. each row on its own
        $rows = [];
        foreach ($cells as $c) {
            $rows[] = $this->row($c);
        }

        // 2. the same address twice in the file
        $groups = [];
        foreach ($rows as $i => $r) {
            if ($r['entry'] !== null) {
                $groups[self::key($r['entry']['from'])][] = $i;
            }
        }
        foreach ($groups as $idx) {
            if (count($idx) < 2) {
                continue;
            }
            $sigs = array_unique(array_map(fn ($i) => self::signature($rows[$i]['entry']), $idx));
            $nums = implode(', ', array_map(fn ($i) => $rows[$i]['row'], $idx));
            foreach ($idx as $k => $i) {
                if (count($sigs) > 1) {
                    $rows[$i] = $this->fail($rows[$i], self::say($this->tr, 'This address is in the file more than once (rows {rows}) with different targets.', ['rows' => $nums]));
                } elseif ($k > 0) {
                    $rows[$i]['state'] = 'duplicate';
                    $rows[$i]['message'] = self::say($this->tr, 'Same as row {row}.', ['row' => $rows[$idx[0]]['row']]);
                }
            }
        }

        // 3. loops and chains through other redirects (the file's and the ones that stay)
        $targets = [];
        foreach ($current as $k => $e) {
            if (($t = $this->localTarget($e)) !== null) {
                $targets[$k] = $t;
            }
        }
        foreach ($rows as $r) {
            if ($r['state'] === 'ok') {
                unset($targets[self::key($r['entry']['from'])]);
                if (($t = $this->localTarget($r['entry'])) !== null) {
                    $targets[self::key($r['entry']['from'])] = $t;
                }
            }
        }
        foreach ($rows as $i => $r) {
            if ($r['state'] !== 'ok' || !isset($targets[self::key($r['entry']['from'])])) {
                continue;
            }
            $path = [$r['entry']['from']];
            $seen = [self::key($r['entry']['from']) => true];
            $at = $targets[self::key($r['entry']['from'])];
            while (isset($targets[self::key($at)]) && !isset($seen[self::key($at)]) && count($path) < 20) {
                $path[] = $at;
                $seen[self::key($at)] = true;
                $at = $targets[self::key($at)];
            }
            $path[] = $at;
            if (isset($seen[self::key($at)])) {
                $rows[$i] = $this->fail($r, self::say($this->tr, 'Redirect loop: {path}', ['path' => implode(' → ', $path)]));
            } elseif (count($path) > 2) {
                $rows[$i]['note'] = self::say($this->tr, 'Visitors are sent on more than once ({path}). Pointing straight at {to} is faster.', ['path' => implode(' → ', $path), 'to' => $at]);
            }
        }

        // 4. compared with the current redirects
        $result = $replace ? [] : $current;
        $inFile = [];
        foreach ($rows as $i => $r) {
            if ($r['from'] !== '' && $r['key'] !== null) {
                $inFile[$r['key']] = true;
            }
            if ($r['state'] !== 'ok') {
                continue;
            }
            $k = self::key($r['entry']['from']);
            $old = $current[$k] ?? null;
            if ($old === null) {
                $rows[$i]['state'] = 'add';
                $result[$k] = $r['entry'];
            } elseif (self::signature($old) === self::signature($r['entry'])) {
                $rows[$i]['state'] = 'same';
                $result[$k] = $old;
            } else {
                $rows[$i]['old'] = $this->describe($old);
                if ($keepExisting) {
                    $rows[$i]['state'] = 'keep';
                    $result[$k] = $old;
                } else {
                    $rows[$i]['state'] = 'change';
                    $result[$k] = $r['entry'];
                }
            }
        }
        $removed = [];
        if ($replace) {
            foreach ($current as $k => $e) {
                if (!isset($result[$k])) {
                    if (isset($inFile[$k])) {
                        $result[$k] = $e; // the file's row for it has a problem: leave the address as it is
                    } else {
                        $removed[] = ['from' => (string) $e['from'], 'auto' => (string) ($e['auto'] ?? '')] + $this->describe($e);
                    }
                }
            }
        }
        ksort($result);
        $counts = array_fill_keys(['add', 'change', 'same', 'keep', 'duplicate', 'invalid'], 0);
        foreach ($rows as $r) {
            $counts[$r['state']]++;
        }
        $counts['remove'] = count($removed);
        $counts['auto_removed'] = count(array_filter($removed, fn ($e) => $e['auto'] !== ''));
        $rows = array_map(static function (array $r): array {
            unset($r['entry'], $r['key']);
            return $r;
        }, $rows);
        return ['rows' => $rows, 'removed' => $removed, 'entries' => array_values($result), 'counts' => $counts,
            'changes' => $counts['add'] + $counts['change'] + $counts['remove']];
    }

    /** One row checked on its own: the entry it would become, or why it can't be imported. */
    private function row(array $c): array
    {
        $r = ['row' => (int) $c['row'], 'from' => trim($c['from']), 'to' => trim($c['to']), 'status' => trim($c['status']),
            'state' => 'ok', 'message' => null, 'note' => null, 'title' => null, 'old' => null, 'entry' => null, 'key' => null];
        [$from, $error, $note] = $this->from($r['from']);
        if ($from !== null) {
            $r['key'] = self::key($from);
            $r['from'] = $from;
        }
        if ($error !== null) {
            return $this->fail($r, $error);
        }
        $r['note'] = $note;

        $s = mb_strtolower($r['status']);
        if ($s === '') {
            $status = $r['to'] === '' ? null : 301;
        } elseif (in_array($s, ['gone', 'törölt', 'torolt', 'megszűnt', 'megszunt'], true)) {
            $status = 410;
        } elseif (preg_match('/^(\d{3})(?:\.0+)?\b/', $s, $m) && in_array((int) $m[1], self::STATUSES, true)) {
            $status = (int) $m[1];
        } else {
            return $this->fail($r, self::say($this->tr, 'Unknown status “{status}”. Use 301, 302, 307, 308 or 410.', ['status' => $r['status']]));
        }
        if ($status === null) {
            return $this->fail($r, self::say($this->tr, 'No new address. To tell visitors the page is gone for good, write 410 as the status.'));
        }
        $r['status'] = (string) $status;
        if ($status === 410) {
            if ($r['to'] !== '') {
                $r['note'] = self::say($this->tr, 'The new address is ignored: 410 means the page is gone.');
                $r['to'] = '';
            }
            $r['entry'] = ['from' => $from, 'status' => 410];
            return $r;
        }
        if ($r['to'] === '') {
            return $this->fail($r, self::say($this->tr, 'No new address.'));
        }

        [$to, $error, $toNote] = $this->to($r['to']);
        if ($error !== null) {
            return $this->fail($r, $error);
        }
        $r['note'] ??= $toNote;
        if (is_array($to)) {
            $page = $this->byId[$to['page'] . '|' . $to['lang']];
            $r['to'] = $page['path'];
            $r['title'] = $page['title'];
        } else {
            $r['to'] = $to;
            if (str_starts_with($to, '/') && self::key($to) === self::key($from)) {
                return $this->fail($r, self::say($this->tr, 'Redirect loop: the address points at itself.'));
            }
        }
        $r['entry'] = ['from' => $from, 'to' => $to] + ($status !== 301 ? ['status' => $status] : []);
        return $r;
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} the old address as a path, an error, a note */
    private function from(string $raw): array
    {
        $note = null;
        if ($raw === '') {
            return [null, self::say($this->tr, 'The old address is empty.'), null];
        }
        if (preg_match('#^https?://#i', $raw)) {
            $parts = parse_url($raw);
            if ($parts === false || !isset($parts['host'])) {
                return [null, self::say($this->tr, 'The old address is not a valid web address.'), null];
            }
            if (isset($parts['query'])) {
                return [null, self::say($this->tr, 'Addresses with a ? part cannot be redirected one by one: the server rules ignore everything after the ?.'), null];
            }
            $raw = $parts['path'] ?? '/';
            $note = self::say($this->tr, 'Only the path of the full address is used.');
        }
        $raw = (string) preg_replace('/#.*$/s', '', $raw);
        if (str_contains($raw, '?')) {
            return [$raw, self::say($this->tr, 'Addresses with a ? part cannot be redirected one by one: the server rules ignore everything after the ?.'), null];
        }
        if (!str_starts_with($raw, '/')) {
            return [$raw, self::say($this->tr, 'The old address must start with /.'), null];
        }
        if (preg_match('/%[0-9A-Fa-f]{2}/', $raw)) {
            $decoded = rawurldecode($raw);
            if (mb_check_encoding($decoded, 'UTF-8')) {
                $raw = $decoded; // the server compares the decoded path
            }
        }
        if (!Redirects::safeTarget($raw) || preg_match('#(^|/)\.\.?(/|$)#', $raw)) {
            return [$raw, self::say($this->tr, 'The old address may not contain spaces, quotes, backslashes or ./.. parts.'), null];
        }
        if ($raw === $this->endpoint || str_starts_with($raw, $this->endpoint . '/')) {
            return [$raw, self::say($this->tr, 'This address is inside Lou’s own folder ({folder}).', ['folder' => $this->endpoint . '/']), null];
        }
        if (isset($this->live[self::key($raw)])) {
            return [$raw, self::say($this->tr, 'This is the address of a page on the site. A redirect would hide the page.'), null];
        }
        return [$raw, null, $note];
    }

    /** @return array{0: string|array{page: string, lang: string}|null, 1: ?string, 2: ?string} target, error, note */
    private function to(string $raw): array
    {
        // a page id ("contact" or "contact|en"), as assistants and site/redirects.json write it
        if (preg_match('/^([a-z0-9][a-z0-9-]*)(?:\|([a-z]{2}))?$/', $raw, $m)) {
            $lang = $m[2] ?? $this->site->defaultLanguage();
            if (isset($this->byId["{$m[1]}|$lang"])) {
                return [['page' => $m[1], 'lang' => $lang], null, null];
            }
        }
        $site = parse_url($this->siteUrl);
        if (preg_match('#^https?://#i', $raw)) {
            $parts = parse_url($raw);
            if ($parts === false || !isset($parts['host'])) {
                return [null, self::say($this->tr, 'The new address is not a valid web address.'), null];
            }
            $own = is_array($site) && strcasecmp((string) ($site['host'] ?? ''), $parts['host']) === 0
                && (int) ($site['port'] ?? 0) === (int) ($parts['port'] ?? 0);
            if ($own && !isset($parts['query']) && !isset($parts['fragment'])) {
                $raw = $parts['path'] ?? '/';
            } elseif (!Redirects::safeTarget($raw)) {
                return [null, self::say($this->tr, 'The new address may not contain spaces, quotes or backslashes.'), null];
            } else {
                return [$raw, null, null];
            }
        }
        if (!str_starts_with($raw, '/')) {
            return [null, self::say($this->tr, 'The new address must start with / (a page on this site) or https://.'), null];
        }
        if (!Redirects::safeTarget($raw)) {
            return [null, self::say($this->tr, 'The new address may not contain spaces, quotes or backslashes.'), null];
        }
        $key = self::key(rawurldecode($raw));
        if (isset($this->pages[$key])) {
            $p = $this->pages[$key];
            return [['page' => $p['page'], 'lang' => $p['lang']], null, null];
        }
        return [$raw, null, self::say($this->tr, 'There is no page at this address yet. Check that it exists after you publish.')];
    }

    /** Where on this site an entry sends visitors (a path), or null for 410 and other sites. */
    private function localTarget(array $e): ?string
    {
        $to = $e['to'] ?? null;
        if ((int) ($e['status'] ?? 301) === 410) {
            return null;
        }
        if (is_array($to)) {
            return $this->byId[($to['page'] ?? '') . '|' . ($to['lang'] ?? '')]['path'] ?? null;
        }
        return is_string($to) && str_starts_with($to, '/') ? $to : null;
    }

    private function fail(array $r, string $message): array
    {
        $r['state'] = 'invalid';
        $r['message'] = $message;
        $r['entry'] = null;
        return $r;
    }

    /** An entry in the words the preview uses: to (path or URL), title (page), status. */
    private function describe(array $e): array
    {
        $status = (int) ($e['status'] ?? 301);
        $to = $e['to'] ?? '';
        $title = null;
        if ($status === 410) {
            $to = '';
        } elseif (is_array($to)) {
            $page = $this->byId[($to['page'] ?? '') . '|' . ($to['lang'] ?? '')] ?? null;
            $title = $page['title'] ?? null;
            $to = $page['path'] ?? (string) ($to['page'] ?? '');
        }
        return ['to' => (string) $to, 'title' => $title, 'status' => (string) $status];
    }

    /** What an entry does, for comparing: the target and the status. */
    private static function signature(array $e): string
    {
        $status = (int) ($e['status'] ?? 301);
        if ($status === 410) {
            return '410';
        }
        $to = $e['to'] ?? '';
        return $status . ' ' . (is_array($to) ? 'page:' . ($to['page'] ?? '') . '|' . ($to['lang'] ?? '') : rtrim((string) $to, '/'));
    }

    /** Addresses match with or without the trailing slash, like the server rules. */
    private static function key(string $path): string
    {
        return rtrim($path, '/') ?: '/';
    }

    private static function say(?\Closure $tr, string $text, array $vars = []): string
    {
        if ($tr !== null) {
            return (string) $tr($text, $vars);
        }
        return strtr($text, array_combine(array_map(fn ($k) => '{' . $k . '}', array_keys($vars)), array_map('strval', $vars)) ?: []);
    }
}
