<?php

declare(strict_types=1);

namespace Lou\Support;

use Lou\LouException;

/**
 * Just enough of the Excel .xlsx format to exchange a table of text: one sheet in, one sheet out.
 * An .xlsx file is a zip of XML files (Office Open XML, ECMA-376). Reading takes the first sheet's cell values
 * (shared strings, inline strings, numbers, booleans); formulas count as the value Excel saved with them.
 * Styles, dates and merged cells are ignored. Writing makes a sheet of text cells with a bold first row.
 *
 * Uses ZipArchive and DOM, which Lou needs anyway (backups, rich text), instead of a spreadsheet library.
 */
final class Xlsx
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Largest XML part we unpack: a zip bomb must not fill the memory. */
    private const MAX_PART = 20 * 1024 * 1024;

    /** @return list<list<string>> rows of trimmed cells, gaps filled with ''; empty rows are left out */
    public static function read(string $file, int $maxRows = 10000): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw new LouException('This is not an Excel (.xlsx) file');
        }
        try {
            $sheet = self::firstSheet($zip);
            $shared = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $doc = self::xml($zip, 'xl/sharedStrings.xml');
                foreach ($doc->getElementsByTagNameNS(self::NS, 'si') as $si) {
                    $shared[] = self::text($si);
                }
            }
            $doc = self::xml($zip, $sheet);
        } finally {
            $zip->close();
        }
        $rows = [];
        foreach ($doc->getElementsByTagNameNS(self::NS, 'row') as $row) {
            $cells = [];
            $next = 0;
            foreach ($row->getElementsByTagNameNS(self::NS, 'c') as $c) {
                /** @var \DOMElement $c */
                $col = self::column($c->getAttribute('r')) ?? $next;
                if ($col > 1000) {
                    continue;
                }
                $cells += array_fill(0, $col + 1, '');
                $cells[$col] = trim(self::value($c, $shared));
                $next = $col + 1;
            }
            ksort($cells);
            $cells = array_values($cells);
            if (implode('', $cells) === '') {
                continue;
            }
            $rows[] = $cells;
            if (count($rows) > $maxRows) {
                break;
            }
        }
        return $rows;
    }

    /** @param list<list<string>> $rows the first row is the header (bold, frozen) */
    public static function write(array $rows, string $sheetName = 'Sheet1'): string
    {
        $esc = static fn (string $s): string => htmlspecialchars(
            (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $widths = [];
        $data = '';
        foreach (array_values($rows) as $i => $row) {
            $data .= '<row r="' . ($i + 1) . '">';
            foreach (array_values($row) as $j => $value) {
                $widths[$j] = max($widths[$j] ?? 10, min(80, mb_strlen($value) + 2));
                $data .= '<c r="' . self::ref($j) . ($i + 1) . '" t="inlineStr"' . ($i === 0 ? ' s="1"' : '')
                    . '><is><t xml:space="preserve">' . $esc($value) . '</t></is></c>';
            }
            $data .= '</row>';
        }
        $cols = '';
        foreach ($widths as $j => $w) {
            $cols .= '<col min="' . ($j + 1) . '" max="' . ($j + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $parts = [
            '[Content_Types].xml' => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => $head . '<workbook xmlns="' . self::NS . '" xmlns:r="' . self::REL_NS . '">'
                . '<sheets><sheet name="' . $esc(mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], '', $sheetName), 0, 31) ?: 'Sheet1')
                . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => $head . '<styleSheet xmlns="' . self::NS . '">'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
                . '</styleSheet>',
            'xl/worksheets/sheet1.xml' => $head . '<worksheet xmlns="' . self::NS . '">'
                . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
                . ($cols !== '' ? "<cols>$cols</cols>" : '') . "<sheetData>$data</sheetData></worksheet>",
        ];
        $tmp = tempnam(sys_get_temp_dir(), 'lou-xlsx');
        try {
            $zip = new \ZipArchive();
            if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
                throw new LouException('Could not create the Excel file');
            }
            foreach ($parts as $name => $xml) {
                $zip->addFromString($name, $xml);
            }
            $zip->close();
            return (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    /** The path of the first sheet, as the workbook lists it. */
    private static function firstSheet(\ZipArchive $zip): string
    {
        if ($zip->locateName('xl/workbook.xml') === false) {
            throw new LouException('This is not an Excel (.xlsx) file');
        }
        $sheet = self::xml($zip, 'xl/workbook.xml')->getElementsByTagNameNS(self::NS, 'sheet')->item(0);
        $rid = $sheet instanceof \DOMElement ? $sheet->getAttributeNS(self::REL_NS, 'id') : '';
        if ($rid !== '' && $zip->locateName('xl/_rels/workbook.xml.rels') !== false) {
            foreach (self::xml($zip, 'xl/_rels/workbook.xml.rels')->getElementsByTagName('Relationship') as $rel) {
                /** @var \DOMElement $rel */
                if ($rel->getAttribute('Id') === $rid) {
                    $target = $rel->getAttribute('Target');
                    $path = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
                    if (preg_match('#^xl/[A-Za-z0-9_/]+\.xml$#', $path) && $zip->locateName($path) !== false) {
                        return $path;
                    }
                }
            }
        }
        if ($zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            return 'xl/worksheets/sheet1.xml';
        }
        throw new LouException('The Excel file has no sheet');
    }

    private static function xml(\ZipArchive $zip, string $name): \DOMDocument
    {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > self::MAX_PART) {
            throw new LouException('The Excel file is too large');
        }
        $xml = $zip->getFromName($name);
        if ($xml === false || strlen($xml) > self::MAX_PART) {
            throw new LouException('The Excel file is damaged');
        }
        if (preg_match('/<!DOCTYPE/i', $xml)) {
            throw new LouException('The Excel file is damaged'); // no DTDs, so no entity expansion
        }
        $doc = new \DOMDocument();
        if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new LouException('The Excel file is damaged');
        }
        return $doc;
    }

    /** @param list<string> $shared */
    private static function value(\DOMElement $c, array $shared): string
    {
        $type = $c->getAttribute('t');
        if ($type === 'inlineStr') {
            $is = $c->getElementsByTagNameNS(self::NS, 'is')->item(0);
            return $is instanceof \DOMElement ? self::text($is) : '';
        }
        $v = $c->getElementsByTagNameNS(self::NS, 'v')->item(0);
        $raw = $v?->textContent ?? '';
        return match ($type) {
            's'     => $shared[(int) $raw] ?? '',
            'b'     => $raw === '1' ? 'TRUE' : 'FALSE',
            'e'     => '',
            default => $raw,
        };
    }

    /** The text of a string item: its <t> runs, without phonetic hints (<rPh>). */
    private static function text(\DOMElement $el): string
    {
        $out = '';
        foreach ($el->getElementsByTagNameNS(self::NS, 't') as $t) {
            if ($t->parentNode instanceof \DOMElement && $t->parentNode->localName === 'rPh') {
                continue;
            }
            $out .= $t->textContent;
        }
        return $out;
    }

    /** "C7" → 2 */
    private static function column(string $ref): ?int
    {
        if (!preg_match('/^([A-Z]{1,3})[0-9]*$/', $ref, $m)) {
            return null;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    /** 2 → "C" */
    private static function ref(int $col): string
    {
        $s = '';
        for ($n = $col + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    }
}
