<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Content\History;
use Lou\Content\RedirectTable;
use Lou\Content\Site;
use Lou\LouException;
use Lou\Support\Csv;
use Lou\Support\Fs;
use Lou\Support\Xlsx;

function redirect_table(App $app): RedirectTable
{
    return new RedirectTable(Site::load($app), 'https://example.com', $app->endpoint());
}

/** Rows as an uploaded file would give them: header first. */
function redirect_plan(App $app, array $sheet, array $entries = [], bool $replace = false, bool $keep = false): array
{
    return redirect_table($app)->plan(RedirectTable::cells($sheet), $entries, $replace, $keep);
}

function redirect_state(array $plan, int $row): array
{
    foreach ($plan['rows'] as $r) {
        if ($r['row'] === $row) {
            return $r;
        }
    }
    throw new RuntimeException("no row $row");
}

test('csv: reads BOM, semicolons, quoted line breaks and old code pages; writes formula-safe cells', function () {
    $rows = Csv::read("\xEF\xBB\xBFFrom;To;Status\r\n/a/;\"/b/;x\";301\r\n\r\n\"/c\n2/\";/d/;\n");
    check($rows === [['From', 'To', 'Status'], ['/a/', '/b/;x', '301'], ["/c\n2/", '/d/', '']], json_encode($rows));
    check(Csv::read("a\tb\n1\t2\n") === [['a', 'b'], ['1', '2']], 'tabs');
    check(Csv::read("/r\xE9gi/,/x/\n")[0][0] === '/régi/', 'Windows-1252 is converted');
    check(count(Csv::read(str_repeat("/a/,/b/\n", 50), 10)) === 11, 'stops after the row limit (+1 so the caller can tell)');
    $out = Csv::write([['From', 'To'], ['=HYPERLINK("x")', '/ok/']]);
    check(str_starts_with($out, "\xEF\xBB\xBF") && str_contains($out, "'=HYPERLINK"), $out);
});

test('xlsx: what Lou writes it reads back; shared strings, gaps, numbers and phonetic hints are understood', function () {
    $rows = [['From', 'To', 'Status'], ['/régi/', 'https://example.com/?a=1&b="2"', '410'], ['/x/', '', '']];
    $file = sys_get_temp_dir() . '/lou-test-' . bin2hex(random_bytes(4)) . '.xlsx';
    register_shutdown_function(fn () => @unlink($file));
    file_put_contents($file, Xlsx::write($rows, 'Redirects'));
    $zip = new ZipArchive();
    check($zip->open($file) === true && $zip->locateName('xl/worksheets/sheet1.xml') !== false && $zip->locateName('[Content_Types].xml') !== false, 'a valid package');
    $zip->close();
    check(Xlsx::read($file) === [['From', 'To', 'Status'], ['/régi/', 'https://example.com/?a=1&b="2"', '410'], ['/x/', '', '']], json_encode(Xlsx::read($file)));

    // the way Excel itself saves: shared strings, a sheet found through the workbook's relationships, empty cells skipped
    $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', "<workbook $ns xmlns:r=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships\"><sheets><sheet name=\"A\" sheetId=\"1\" r:id=\"rId7\"/></sheets></workbook>");
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId7" Type="x" Target="worksheets/data.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', "<sst $ns><si><t>/old/</t></si><si><r><t>/ne</t></r><r><t>w/</t></r><rPh><t>ignored</t></rPh></si></sst>");
    $zip->addFromString('xl/worksheets/data.xml', "<worksheet $ns><sheetData><row r=\"1\"><c r=\"A1\" t=\"s\"><v>0</v></c><c r=\"C1\" t=\"s\"><v>1</v></c><c r=\"D1\"><v>301</v></c></row>"
        . '<row r="3"><c r="B3" t="b"><v>1</v></c></row></sheetData></worksheet>');
    $zip->close();
    check(Xlsx::read($file) === [['/old/', '', '/new/', '301'], ['', 'TRUE']], json_encode(Xlsx::read($file)));

    // no DTDs (entity expansion), and other zips are refused
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "aaaa">]><workbook/>');
    $zip->close();
    try {
        Xlsx::read($file);
        check(false, 'a DTD is refused');
    } catch (LouException $e) {
        check($e->getMessage() === 'The Excel file is damaged', $e->getMessage());
    }
    file_put_contents($file, 'not a zip');
    try {
        Xlsx::read($file);
        check(false, 'not a zip');
    } catch (LouException $e) {
        check($e->getMessage() === 'This is not an Excel (.xlsx) file', $e->getMessage());
    }
});

test('redirect import: header names, page targets, statuses and every kind of bad row', function () {
    $app = new App(install());
    $plan = redirect_plan($app, [
        ['Old URL', 'New URL', 'Code'],
        ['/regi-oldal/', '/kapcsolat/', ''],                     // 2: a page → stored as its id
        ['https://old.example.org/2019/offer', 'https://shop.example.com/', '302'], // 3: path of a full address, external target
        ['/megszunt/', '', '410'],                              // 4
        ['/r%C3%A9gi/', 'about|en', '301 Moved Permanently'],   // 5: decoded; page id with language
        ['/rolunk/', '/kapcsolat/', ''],                        // 6: a live page
        ['/q/?id=4', '/kapcsolat/', ''],                        // 7: query
        ['old', '/kapcsolat/', ''],                             // 8: no slash
        ['/x/', '', ''],                                        // 9: no target, no 410
        ['/y/', '/y', ''],                                      // 10: itself
        ['/z/', '/kapcsolat/', '303'],                          // 11: unknown status
        ['/_lou/admin.php', '/', ''],                           // 12: Lou's folder
        ['/sp ace/', '/', ''],                                  // 13
        ['/w/', 'javascript:alert(1)', ''],                     // 14
        ['/gone/', '/kapcsolat/', 'gone'],                      // 15: 410 wins, target ignored
        ['/later/', '/not-built-yet/', ''],                     // 16: a path with no page: kept, with a note
        ['/own/', 'https://example.com/en/contact/', ''],       // 17: this site's full address → page
    ]);
    $e = fn (int $row) => redirect_state($plan, $row);
    check($e(2)['state'] === 'add' && $e(2)['title'] !== null, json_encode($e(2)));
    check($e(3)['state'] === 'add' && $e(3)['from'] === '/2019/offer' && $e(3)['note'] !== null, json_encode($e(3)));
    check($e(5)['state'] === 'add' && $e(5)['from'] === '/régi/' && $e(5)['to'] === '/en/about-us/', json_encode($e(5)));
    foreach ([6, 7, 8, 9, 10, 11, 12, 13, 14] as $row) {
        check($e($row)['state'] === 'invalid' && $e($row)['message'] !== '', "row $row: " . json_encode($e($row)));
    }
    check($e(15)['state'] === 'add' && $e(15)['status'] === '410' && $e(15)['to'] === '', json_encode($e(15)));
    check($e(16)['state'] === 'add' && str_contains((string) $e(16)['note'], 'no page'), json_encode($e(16)));
    $byFrom = array_column($plan['entries'], null, 'from');
    check($byFrom['/regi-oldal/']['to'] === ['page' => 'contact', 'lang' => 'hu'], 'page targets are stored by id');
    check($byFrom['/régi/']['to'] === ['page' => 'about', 'lang' => 'en'] && !isset($byFrom['/régi/']['status']), '301 is the default and not stored');
    check($byFrom['/2019/offer'] === ['from' => '/2019/offer', 'to' => 'https://shop.example.com/', 'status' => 302], json_encode($byFrom['/2019/offer']));
    check($byFrom['/megszunt/'] === ['from' => '/megszunt/', 'status' => 410], '410');
    check($byFrom['/own/']['to'] === ['page' => 'contact', 'lang' => 'en'], 'own full address → page');
    check($plan['counts']['invalid'] === 9 && $plan['changes'] === 7, json_encode($plan['counts']));

    // no header row: columns A, B, C
    $plan = redirect_plan($app, [['/a/', '/kapcsolat/'], ['/b/', '', '410']]);
    check($plan['counts']['add'] === 2, 'no header: ' . json_encode($plan['counts']));
    try {
        RedirectTable::cells(array_fill(0, RedirectTable::MAX_ROWS + 2, ['/a/', '/b/']));
        check(false, 'too many rows');
    } catch (LouException) {
    }
});

test('redirect import: duplicates, conflicts with current redirects, loops, chains, merge and replace', function () {
    $app = new App(install());
    $current = [
        ['from' => '/auto/', 'to' => ['page' => 'services', 'lang' => 'hu'], 'auto' => 'moved'],
        ['from' => '/keep/', 'to' => ['page' => 'contact', 'lang' => 'hu']],
        ['from' => '/old/', 'to' => 'https://elsewhere.example/'],
        ['from' => '/step/', 'to' => '/next/'],
    ];
    $sheet = [
        ['From', 'To', 'Status'],
        ['/keep', '/kapcsolat/', ''],         // 2: same as current (trailing slash does not matter)
        ['/old/', '/kapcsolat/', ''],         // 3: changes the current target
        ['/new/', '/kapcsolat/', ''],         // 4
        ['/new/', '/kapcsolat/', '301'],      // 5: same row again → duplicate
        ['/twice/', '/kapcsolat/', ''],       // 6 + 7: different targets → both refused
        ['/twice/', '/rolunk/', ''],
        ['/next/', '/step/', ''],             // 8: /step/ → /next/ → /step/ is a loop
        ['/a/', '/b/', ''],                   // 9: chain /a/ → /b/ → /szolgaltatasok/
        ['/b/', '/szolgaltatasok/', ''],
    ];
    $merge = redirect_plan($app, $sheet, $current);
    $e = fn (int $row) => redirect_state($merge, $row);
    check($e(2)['state'] === 'same', json_encode($e(2)));
    check($e(3)['state'] === 'change' && $e(3)['old']['to'] === 'https://elsewhere.example/', json_encode($e(3)));
    check($e(4)['state'] === 'add' && $e(5)['state'] === 'duplicate', json_encode([$e(4), $e(5)]));
    check($e(6)['state'] === 'invalid' && $e(7)['state'] === 'invalid' && str_contains($e(6)['message'], '6, 7'), json_encode($e(6)));
    check($e(8)['state'] === 'invalid' && str_contains($e(8)['message'], 'loop'), json_encode($e(8)));
    check($e(9)['state'] === 'add' && str_contains((string) $e(9)['note'], '/a/ → /b/ → /szolgaltatasok/'), json_encode($e(9)));
    $froms = array_column($merge['entries'], 'from');
    check(in_array('/auto/', $froms, true) && in_array('/step/', $froms, true) && !in_array('/next/', $froms, true), 'merge keeps the rest: ' . json_encode($froms));
    $byFrom = array_column($merge['entries'], null, 'from');
    check($byFrom['/old/']['to'] === ['page' => 'contact', 'lang' => 'hu'] && $byFrom['/auto/']['auto'] === 'moved', 'changed; untouched ones keep their auto flag');

    $kept = redirect_plan($app, $sheet, $current, false, true);
    check(redirect_state($kept, 3)['state'] === 'keep' && array_column($kept['entries'], null, 'from')['/old/']['to'] === 'https://elsewhere.example/', 'keep current targets');

    $replace = redirect_plan($app, $sheet, $current, true);
    $removed = array_column($replace['removed'], 'from');
    check($removed === ['/auto/', '/step/'], 'replace removes what the file lacks: ' . json_encode($removed));
    check($replace['counts']['auto_removed'] === 1, 'and says which were automatic');
    check(!in_array('/auto/', array_column($replace['entries'], 'from'), true) && in_array('/keep/', array_column($replace['entries'], 'from'), true), 'replace result');
});

test('redirect export: the columns the import reads, and a round trip changes nothing', function () {
    $app = new App(install());
    $entries = [
        ['from' => '/a/', 'to' => ['page' => 'contact', 'lang' => 'en'], 'auto' => 'moved'],
        ['from' => '/b/', 'to' => 'https://example.org/', 'status' => 302],
        ['from' => '/c/', 'status' => 410],
    ];
    $rows = redirect_table($app)->export($entries);
    check($rows[0] === ['From', 'To', 'Status', 'Note'] && $rows[1][1] === '/en/contact/' && $rows[2][2] === '302' && $rows[3][1] === '' && $rows[3][2] === '410', json_encode($rows));
    check(str_starts_with($rows[1][3], 'Automatic'), 'automatic entries are noted');
    $plan = redirect_plan($app, Csv::read(Csv::write($rows)), $entries, true);
    check($plan['changes'] === 0 && $plan['counts']['same'] === 3, 'round trip: ' . json_encode($plan['counts']));
});

test('admin: export, upload, preview, apply with History, undo, and the guards around them', function () {
    [$admin, , $app, $db] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    Fs::writeJson("{$app->siteDir}/redirects.json", [['from' => '/old/', 'to' => 'https://elsewhere.example/']]);

    $page = $admin->handle(admin_req('GET', 'redirects', [], $html))->body;
    contains($page, 'r=redirects-export&amp;format=xlsx');
    contains($page, 'r=redirects-import');
    $csv = $admin->handle(admin_req('GET', 'redirects-export', [], ['query' => ['format' => 'csv']]));
    check(str_contains($csv->headers['Content-Type'], 'text/csv') && str_contains($csv->body, '/old/,https://elsewhere.example/,301'), $csv->body);
    $xlsx = $admin->handle(admin_req('GET', 'redirects-export', [], ['query' => ['format' => 'xlsx']]));
    check(str_starts_with($xlsx->body, "PK\x03\x04") && str_contains($xlsx->headers['Content-Disposition'], '.xlsx'), 'xlsx download');

    check(str_contains($admin->handle(admin_req('GET', 'redirects-import', [], $html))->body, 'name="file"'), 'upload form');
    $tmp = sys_get_temp_dir() . '/lou-test-' . bin2hex(random_bytes(4)) . '.csv';
    register_shutdown_function(fn () => @unlink($tmp));
    file_put_contents($tmp, "From;To;Status\n/old/;/kapcsolat/;\n/new/;/en/contact/;\n/rolunk/;/;\n");
    $upload = fn (array $post = []) => $admin->handle(admin_req('POST', 'redirects-import', $post + ['mode' => 'merge'], $html,
        ['file' => ['name' => 'list.csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]]));
    $r = $upload();
    check($r->status === 303 && preg_match('/id=([a-f0-9]{24})/', $r->headers['Location'], $m), json_encode($r->headers));
    $id = $m[1];
    check(Fs::readJson("{$app->siteDir}/redirects.json") === [['from' => '/old/', 'to' => 'https://elsewhere.example/']], 'uploading changes nothing');

    $preview = $admin->handle(admin_req('GET', 'redirects-import', [], $html + ['query' => ['id' => $id]]))->body;
    contains($preview, 'Import 2 changes');
    contains($preview, 'This is the address of a page on the site.');
    contains($preview, 'Use the file’s target');
    preg_match('/name="base" value="([a-f0-9]{64})"/', $preview, $b);

    // without the CSRF token nothing happens
    $r = $admin->handle(admin_req('POST', 'redirects-import-apply', ['id' => $id, 'mode' => 'merge', 'base' => $b[1], '_csrf' => 'wrong'], $html));
    check($r->status === 403 || $r->status === 400, "csrf: {$r->status}");
    // a change since the preview means checking again
    Fs::writeJson("{$app->siteDir}/redirects.json", [['from' => '/old/', 'to' => 'https://elsewhere.example/'], ['from' => '/x/', 'status' => 410]]);
    $r = $admin->handle(admin_req('POST', 'redirects-import-apply', ['id' => $id, 'mode' => 'merge', 'base' => $b[1]], $html));
    check(str_contains($r->body, 'Check the preview again'), 'stale preview refused');
    Fs::writeJson("{$app->siteDir}/redirects.json", [['from' => '/old/', 'to' => 'https://elsewhere.example/']]);

    $r = $admin->handle(admin_req('POST', 'redirects-import-apply', ['id' => $id, 'mode' => 'merge', 'existing' => 'file', 'base' => $b[1]], $html));
    check($r->status === 303, 'applied');
    $saved = array_column(Fs::readJson("{$app->siteDir}/redirects.json"), null, 'from');
    check($saved['/old/']['to'] === ['page' => 'contact', 'lang' => 'hu'] && $saved['/new/']['to'] === ['page' => 'contact', 'lang' => 'en'] && count($saved) === 2, json_encode($saved));
    $h = (new History($app))->all('redirects.json');
    check(count($h) === 1 && str_contains($h[0]['submissions'][0]['summary'], '1 new, 1 changed, 0 removed'), json_encode($h));
    check(str_contains((new History($app))->diffs($h[0]['id'])['redirects.json'], 'elsewhere.example'), 'History has the old version');
    check($db->run("SELECT COUNT(*) FROM audit_log WHERE action = 'redirects-import'")->fetchColumn() == 1, 'audited');
    $r = $admin->handle(admin_req('POST', 'redirects-import-apply', ['id' => $id, 'mode' => 'merge', 'base' => $b[1]], $html));
    check(str_contains($r->body, 'expired or was already applied'), 'one use only');

    // the build accepts what the import wrote
    (new Builder($app))->build();
    contains((string) file_get_contents($app->outputDir() . '/.htaccess'), 'RedirectMatch 301 "^/new/?$" "/en/contact/"');

    // undo, offered while nothing else changed the redirects (the build above rewrote the file in the same form)
    $page = $admin->handle(admin_req('GET', 'redirects', [], $html))->body;
    contains($page, 'Undo the import');
    $admin->handle(admin_req('POST', 'redirects-import-undo', [], $html));
    check(Fs::readJson("{$app->siteDir}/redirects.json") === [['from' => '/old/', 'to' => 'https://elsewhere.example/']], 'undone');
    check(count((new History($app))->all('redirects.json')) === 2, 'the undo is in History too');
    check(!str_contains($admin->handle(admin_req('GET', 'redirects', [], $html))->body, 'Undo the import'), 'nothing more to undo');

    // replace mode asks before removing; editors may not import
    file_put_contents($tmp, "/brand-new/,/kapcsolat/\n");
    preg_match('/id=([a-f0-9]{24})/', $upload(['mode' => 'replace'])->headers['Location'], $m);
    $preview = $admin->handle(admin_req('GET', 'redirects-import', [], $html + ['query' => ['id' => $m[1]]]))->body;
    contains($preview, 'data-confirm="Remove 1 redirect that is not in the file?"');
    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'redirects-export', [], $html))->status === 403, 'editors cannot export');
    check($editor->handle(admin_req('POST', 'redirects-import', [], $html))->status === 403, 'editors cannot import');

    // another person's pending import is not yours to apply
    [$other, , $app2] = admin_setup();
    check(str_contains($other->handle(admin_req('GET', 'redirects-import', [], $html + ['query' => ['id' => str_repeat('a', 24)]]))->body, 'expired'), 'unknown id');

    // a spreadsheet that is not one
    file_put_contents($tmp, 'PK' . "\x03\x04" . 'garbage');
    check(str_contains($upload()->body, 'This is not an Excel (.xlsx) file'), 'broken xlsx');
});
