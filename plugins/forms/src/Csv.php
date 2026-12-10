<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\Db\Database;

/** Submissions as CSV (admin export and `php lou submissions`). Cells that a spreadsheet would run as a formula get a ' first. */
final class Csv
{
    public static function submissions(Database $db, ?string $form, bool $bom = false): string
    {
        $rows = $db->run('SELECT id, form, lang, status, created_at, data FROM submissions' . ($form !== null && $form !== '' ? ' WHERE form = ?' : '') . ' ORDER BY id',
            $form !== null && $form !== '' ? [$form] : [])->fetchAll();
        $keys = [];
        foreach ($rows as $r) {
            $keys += array_flip(array_keys(json_decode($r['data'], true) ?: []));
        }
        $keys = array_map('strval', array_keys($keys));
        $fh = fopen('php://temp', 'r+');
        if ($bom) {
            fwrite($fh, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8
        }
        fputcsv($fh, ['id', 'form', 'lang', 'status', 'created_at', ...$keys], ',', '"', '');
        foreach ($rows as $r) {
            $d = json_decode($r['data'], true) ?: [];
            $cells = array_map(static fn (string $k): string => preg_match('/^[=+\-@\t\r]/', (string) ($d[$k] ?? '')) ? "'" . $d[$k] : (string) ($d[$k] ?? ''), $keys);
            fputcsv($fh, [$r['id'], $r['form'], $r['lang'], $r['status'], $r['created_at'], ...$cells], ',', '"', '');
        }
        rewind($fh);
        return (string) stream_get_contents($fh);
    }
}
