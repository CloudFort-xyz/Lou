<?php

declare(strict_types=1);

namespace Lou\Support;

/**
 * CSV in and out, the way spreadsheet apps write it: UTF-8 with or without a BOM, comma, semicolon (Excel in
 * many European locales) or tab separated, quoted cells may hold separators and line breaks.
 */
final class Csv
{
    /** @return list<list<string>> rows of trimmed cells; empty rows are left out */
    public static function read(string $bytes, int $maxRows = 10000): array
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        } elseif (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            // "Unicode text" from Excel is UTF-16 with tabs
            $bytes = (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', str_starts_with($bytes, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
        }
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            // older Excel versions save CSV in the Windows code page
            $bytes = (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        $delimiter = self::delimiter($bytes);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $bytes);
        rewind($fh);
        $rows = [];
        while (($cells = fgetcsv($fh, null, $delimiter, '"', '')) !== false) {
            $cells = array_map(static fn ($c) => trim((string) $c), $cells);
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[] = $cells;
            if (count($rows) > $maxRows) {
                break;
            }
        }
        fclose($fh);
        return $rows;
    }

    /**
     * @param list<list<string>> $rows
     * Starts with a BOM so Excel reads UTF-8. Cells that a spreadsheet would run as a formula get a leading apostrophe.
     */
    public static function write(array $rows): string
    {
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($fh, array_map(self::safeCell(...), $row), ',', '"', '');
        }
        rewind($fh);
        $out = (string) stream_get_contents($fh);
        fclose($fh);
        return $out;
    }

    public static function safeCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    /** The separator used in the first line: whichever of , ; or tab appears most outside quotes. */
    private static function delimiter(string $bytes): string
    {
        $line = '';
        $quoted = false;
        for ($i = 0, $n = min(strlen($bytes), 65536); $i < $n; $i++) {
            $c = $bytes[$i];
            if ($c === '"') {
                $quoted = !$quoted;
            } elseif (!$quoted && ($c === "\n" || $c === "\r")) {
                break;
            } elseif (!$quoted) {
                $line .= $c;
            }
        }
        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
        arsort($counts);
        return current($counts) > 0 ? (string) key($counts) : ',';
    }
}
