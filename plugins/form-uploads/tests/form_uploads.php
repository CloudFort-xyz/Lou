<?php

declare(strict_types=1);

use Lou\App;
use Lou\Db\Database;
use Lou\Env;
use Lou\Http\Request;
use Lou\Integrations;
use Lou\Plugin\Forms\FormProcessor;
use Lou\Plugin\FormUploads\FileField;
use Lou\Plugin\FormUploads\Files;
use Lou\Plugin\FormUploads\Inspector;
use Lou\Plugin\FormUploads\Names;
use Lou\Plugin\FormUploads\Plugin as UploadsPlugin;
use Lou\Plugin\FormUploads\Refused;
use Lou\Plugin\FormUploads\Rules;
use Lou\Support\Fs;

/**
 * A site with an "apply" form that takes files, the built-in check on (light), and Forms with the file field type.
 * @return array{0: FormProcessor, 1: Database, 2: App, 3: ArrayMailer}
 */
function uploads_setup(array $fields = [], array $extra = [], ?int $now = null): array
{
    $form = $extra + ['fields' => $fields + ['email' => 'required|email', 'cv' => 'file|required|types:pdf,docx,images|max_kb:2000'],
        'min_seconds' => 0, 'captcha' => 'builtin', 'actions' => [['store'], ['email', 'to' => ['jobs@example.com']]]];
    [, $db, $http, $mailer, $app, $env] = forms_setup(['apply' => $form], [], [], $now);
    $app = protection_settings($app, ['strength' => 'light']);
    $integrations = new Integrations($app, $env, $http);
    $integrations->useMailer($mailer);
    $p = FormProcessor::withExtensions($app, $db, $integrations, [], [['name' => 'file', 'class' => FileField::class]], $now);
    return [$p, $db, $app, $mailer];
}

/** Posts the apply form the way forms.js does: with a fresh token and a solved puzzle. $files: field => [client name => path]. */
function uploads_post(FormProcessor $p, array $files, array $data = [], string $ip = '203.0.113.7'): Lou\Http\Response
{
    $tok = json_decode($p->handle(new Request('GET', ['token' => 'apply']))->body, true);
    $post = $data + ['form' => 'apply', 'lang' => 'en', 'email' => 'a@example.com', '_token' => $tok['token'], 'pow' => pow_solve($tok['challenge'])];
    $f = [];
    $size = 0;
    foreach ($files as $field => $list) {
        $entry = ['name' => [], 'type' => [], 'tmp_name' => [], 'error' => [], 'size' => []];
        foreach ($list as $name => $path) {
            // a copy, as PHP's own temp file would be: the field moves it away
            $tmp = sys_get_temp_dir() . '/lou-up-' . bin2hex(random_bytes(6));
            copy($path, $tmp);
            $entry['name'][] = $name;
            $entry['type'][] = 'application/octet-stream';
            $entry['tmp_name'][] = $tmp;
            $entry['error'][] = UPLOAD_ERR_OK;
            $entry['size'][] = (int) filesize($tmp);
            $size += (int) filesize($tmp);
        }
        $f[$field] = $entry;
    }
    return $p->handle(new Request('POST', [], $post, ['accept' => 'application/json', 'host' => 'example.com', 'origin' => 'https://example.com'], $ip, $size + 2000, $f));
}

/** Writes fixture files into a temp folder and returns their paths. */
function uploads_fixtures(): array
{
    $dir = sys_get_temp_dir() . '/lou-fx-' . bin2hex(random_bytes(4));
    mkdir($dir);
    register_shutdown_function(fn () => Fs::removeDir($dir));
    $img = imagecreatetruecolor(40, 30);
    imagefill($img, 0, 0, (int) imagecolorallocate($img, 200, 30, 30));
    imagepng($img, "$dir/a.png");
    imagejpeg($img, "$dir/plain.jpg");
    // a JPEG with an EXIF segment (a phone's location would be in here) right after the start marker
    $jpg = (string) file_get_contents("$dir/plain.jpg");
    $exif = "Exif\0\0" . 'GPS-SECRET-47.68N-21.09E';
    file_put_contents("$dir/exif.jpg", substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpg, 2));
    // a PNG whose header claims 50 000 × 50 000 pixels
    $png = (string) file_get_contents("$dir/a.png");
    file_put_contents("$dir/bomb.png", substr($png, 0, 16) . pack('NN', 50000, 50000) . substr($png, 24));
    file_put_contents("$dir/script.pdf", "<?php system(\$_GET['c']); ?>");
    file_put_contents("$dir/image.svg", '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    file_put_contents("$dir/poly.gif", "GIF89a\x01\x00\x01\x00<?php system(\$_GET['c']); ?>");
    $pdf = static fn (string $body): string => "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R $body >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    file_put_contents("$dir/ok.pdf", $pdf(''));
    file_put_contents("$dir/js.pdf", $pdf('/OpenAction << /S /JavaScript /JS (app.alert(1)) >>'));
    file_put_contents("$dir/hidden.pdf", $pdf('/OpenAction << /S /J#61vaScript /J#53 (app.alert(1)) >>'));
    $packed = gzcompress('<< /Type /Action /S /Launch /F (cmd.exe) >>');
    file_put_contents("$dir/packed.pdf", "%PDF-1.5\n3 0 obj\n<< /Type /ObjStm /Length " . strlen($packed) . " /Filter /FlateDecode >>\nstream\n$packed\nendstream\nendobj\n"
        . substr($pdf(''), 9));
    file_put_contents("$dir/encrypted.pdf", str_replace('trailer', "trailer\n<< /Encrypt 5 0 R >>", $pdf('')));
    $docx = static function (string $file, array $extra = []) {
        $z = new ZipArchive();
        $z->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $z->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>');
        foreach ($extra as $name => $content) {
            $z->addFromString($name, $content);
        }
        $z->close();
    };
    $docx("$dir/ok.docx");
    $docx("$dir/macro.docx", ['word/vbaProject.bin' => 'VBA']);
    $many = [];
    for ($i = 0; $i <= Inspector::ZIP_MAX_ENTRIES; $i++) {
        $many["word/media/x$i.txt"] = 'x';
    }
    $docx("$dir/many.docx", $many);
    $docx("$dir/slip.docx", ['../../evil.php' => '<?php']);
    file_put_contents("$dir/notes.txt", "Árvíztűrő\n");
    file_put_contents("$dir/binary.txt", "MZ\0\0\x90");
    file_put_contents("$dir/big.txt", str_repeat('a', 600 * 1024));
    $out = ['dir' => $dir];
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) {
        $out[$f] = "$dir/$f";
    }
    return $out;
}

test('form uploads: rules parse types, groups and limits, and ignore what is never accepted', function () {
    $r = Rules::parse(['required', 'types:pdf,images,svg,exe,jpeg', 'max_kb:999999', 'count:50']);
    check($r->required && $r->types === ['pdf', 'jpg', 'png', 'webp', 'gif'], implode(',', $r->types));
    check($r->maxBytes === Rules::MAX_KB * 1024 && $r->count === Rules::MAX_COUNT, 'ceilings hold');
    check($r->ignored === ['svg', 'exe'], 'never-accepted types are left out: ' . implode(',', $r->ignored));
    check(Rules::parse([])->types === Rules::DEFAULT_TYPES && Rules::parse([])->count === 1, 'defaults');
    check(Rules::parse(['types:pdf,docx'])->accept() === '.pdf,.docx' && Rules::parse(['types:jpg'])->accept() === '.jpg,.jpeg', 'accept');
    check((new FileField())->maxBytes(['max_kb:1000', 'count:2']) === 2 * (1000 * 1024 + 2048), 'size limit for Forms');
});

test('form uploads: the inspector refuses disguised, active and oversized files', function () {
    $fx = uploads_fixtures();
    $all = array_keys(Rules::TYPES);
    $refused = static function (string $file, string $name, string $key) use ($all): void {
        try {
            Inspector::check($file, $name, $all);
            check(false, "$name should be refused");
        } catch (Refused $e) {
            check($e->key === $key, "$name: expected $key, got {$e->key} ({$e->getMessage()})");
        }
    };
    check(Inspector::check($fx['ok.pdf'], 'cv.pdf', $all) === 'pdf', 'a plain PDF passes');
    check(Inspector::check($fx['ok.docx'], 'cv.DOCX', $all) === 'docx', 'a plain docx passes');
    check(Inspector::check($fx['a.png'], 'photo.png', $all) === 'png' && Inspector::check($fx['exif.jpg'], 'p.jpeg', $all) === 'jpg', 'images pass');
    check(Inspector::check($fx['notes.txt'], 'notes.txt', $all) === 'txt', 'UTF-8 text passes');
    $refused($fx['script.pdf'], 'cv.pdf', 'form.error.file_type');          // a script renamed to .pdf
    $refused($fx['image.svg'], 'image.svg', 'form.error.file_type');        // never accepted
    $refused($fx['image.svg'], 'image.png', 'form.error.file_type');        // SVG renamed to .png
    $refused($fx['a.png'], 'photo.pdf', 'form.error.file_type');            // wrong extension for the content
    $refused($fx['bomb.png'], 'bomb.png', 'form.error.file_type');          // 2.5 gigapixels, refused before decoding
    $refused($fx['js.pdf'], 'js.pdf', 'form.error.file_unsafe');
    $refused($fx['hidden.pdf'], 'hidden.pdf', 'form.error.file_unsafe');    // /J#61vaScript
    $refused($fx['packed.pdf'], 'packed.pdf', 'form.error.file_unsafe');    // /Launch inside a compressed stream
    $refused($fx['encrypted.pdf'], 'e.pdf', 'form.error.file_unsafe');
    $refused($fx['macro.docx'], 'macro.docx', 'form.error.file_unsafe');
    $refused($fx['many.docx'], 'many.docx', 'form.error.file_type');
    $refused($fx['slip.docx'], 'slip.docx', 'form.error.file_unsafe');
    $refused($fx['binary.txt'], 'x.txt', 'form.error.file_type');
    try {
        Inspector::check($fx['ok.pdf'], 'cv.pdf', ['jpg']);
        check(false, 'a type the field does not list is refused');
    } catch (Refused $e) {
        check($e->key === 'form.error.file_type', $e->key);
    }
});

test('form uploads: file names are cleaned for showing and downloads; the disk name is random', function () {
    check(Names::clean("../../etc/invoice\u{202E}fdp.exe", 'pdf') === 'invoicefdp.pdf', Names::clean("../../etc/invoice\u{202E}fdp.exe", 'pdf'));
    check(Names::clean("C:\\Users\\x\\Önéletrajz  Kiss\tAnna.PDF", 'pdf') === 'Önéletrajz Kiss Anna.pdf', 'Windows path, whitespace, accents kept');
    check(Names::clean("\0\x1F.", 'png') === 'file.png' && mb_strlen(Names::clean(str_repeat('é', 300) . '.txt', 'txt')) === Names::MAX + 4, 'empty and long names');
    check(Names::clean('photo.HEIC.jpg', 'webp') === 'photo.HEIC.webp', 'only the last extension is replaced');
    check(Names::disposition('Önéletrajz Kiss.pdf') === "attachment; filename=\"oneletrajz-kiss.pdf\"; filename*=UTF-8''%C3%96n%C3%A9letrajz%20Kiss.pdf", Names::disposition('Önéletrajz Kiss.pdf'));
});

test('form uploads: a submission keeps its files outside the website, images re-encoded, and the email names them', function () {
    $fx = uploads_fixtures();
    [$p, $db, $app, $mailer] = uploads_setup(['photos' => 'file|types:images|count:2']);
    $r = uploads_post($p, ['cv' => ['Kiss Anna CV.pdf' => $fx['ok.pdf']], 'photos' => ['me.jpg' => $fx['exif.jpg'], 'b.png' => $fx['a.png']]]);
    check($r->status === 200, "status {$r->status}: {$r->body}");
    $sub = $db->run('SELECT * FROM submissions')->fetch();
    $files = new Files($app, $db);
    $rows = $files->ofSubmission((int) $sub['id']);
    check(count($rows) === 3, 'three files: ' . count($rows));
    $byName = array_column($rows, null, 'field');
    $cv = $byName['cv'];
    check($cv['name'] === 'Kiss Anna CV.pdf' && $cv['ext'] === 'pdf' && preg_match('/^[0-9a-f]{32}$/', $cv['stored']), json_encode($cv));
    $path = $files->path($cv);
    check($path === $app->varDir . '/plugins/form-uploads/' . $sub['id'] . '/' . $cv['stored'] && file_get_contents($path) === file_get_contents($fx['ok.pdf']), 'the PDF is kept as sent, under var/');
    check(hash_file('sha256', $path) === $cv['sha256'], 'checksum');
    check(is_file($app->varDir . '/plugins/form-uploads/.htaccess') && str_contains((string) file_get_contents($app->varDir . '/plugins/form-uploads/.htaccess'), 'Require all denied'), 'deny-all .htaccess');
    $photo = array_values(array_filter($rows, fn (array $r): bool => $r['field'] === 'photos'))[0];
    $bytes = (string) file_get_contents((string) $files->path($photo));
    check(!str_contains($bytes, 'GPS-SECRET') && !str_contains($bytes, 'Exif') && $photo['width'] === 40, 'EXIF and location are gone');
    check(in_array($photo['ext'], ['webp', 'jpg', 'png'], true) && str_ends_with($photo['name'], '.' . $photo['ext']), 'name follows the new format: ' . $photo['name']);
    check(!is_dir($app->root . '/public/form-uploads') && !glob($app->root . '/site/assets/uploads/*/me*'), 'nothing under the web root or site/');
    check(!glob($app->varDir . '/plugins/form-uploads/.tmp/*'), 'no temp files left');

    $data = json_decode($sub['data'], true);
    check($data['cv'] === 'Kiss Anna CV.pdf (1 KB)', 'stored as name (size): ' . $data['cv']);
    $mail = $mailer->sent[0]->text;
    contains($mail, 'cv: Kiss Anna CV.pdf (1 KB)');
    check(!str_contains($mail, '%PDF'), 'no file content in the email');
});

test('form uploads: refusals tell the visitor why, and nothing is stored', function () {
    $fx = uploads_fixtures();
    [$p, $db] = uploads_setup(['photos' => 'file|types:images|count:1']);
    $err = static function (Lou\Http\Response $r): string {
        return implode(' ', (array) (json_decode($r->body, true)['errors'] ?? []));
    };
    $r = uploads_post($p, []);
    check($r->status === 422 && str_contains($err($r), 'required'), 'cv is required: ' . $r->body);
    $r = uploads_post($p, ['cv' => ['cv.pdf' => $fx['script.pdf']]]);
    check($r->status === 422 && str_contains($err($r), 'Allowed: PDF, DOCX, JPG'), $r->body);
    $r = uploads_post($p, ['cv' => ['cv.pdf' => $fx['js.pdf']]]);
    check($r->status === 422 && str_contains($err($r), 'active content'), $r->body);
    $r = uploads_post($p, ['cv' => ['cv.pdf' => $fx['ok.pdf']], 'photos' => ['a.png' => $fx['a.png'], 'b.png' => $fx['a.png']]]);
    check($r->status === 422 && str_contains($err($r), 'at most 1 files'), $r->body);
    $r = uploads_post($p, ['cv' => ['big.pdf' => $fx['ok.pdf']]], [], '203.0.113.7');
    check($r->status === 200, 'a good one passes: ' . $r->body);
    check((int) $db->run('SELECT COUNT(*) FROM submissions')->fetchColumn() === 1, 'only the good one is stored');
    check((int) $db->run('SELECT COUNT(*) FROM submission_files')->fetchColumn() === 1, 'one file');
});

test('form uploads: size limit, storage quota and the per-visitor daily budget', function () {
    $fx = uploads_fixtures();
    [$p, $db, $app] = uploads_setup(['cv' => 'file|required|types:txt|max_kb:500|count:2']);
    $r = uploads_post($p, ['cv' => ['big.txt' => $fx['big.txt']]]);
    check($r->status === 422 && str_contains($r->body, 'at most 0.5 MB'), "{$r->status} {$r->body}");

    [$p, $db, $app] = uploads_setup(['cv' => 'file|required|types:txt|max_kb:1000']);
    Lou\Settings::update($app, static function (array $s): array {
        $s['plugins']['form-uploads']['settings'] = ['quota_mb' => 500, 'visitor_mb' => 1, 'keep_days' => 90];
        return $s;
    });
    check(uploads_post($p, ['cv' => ['a.txt' => $fx['big.txt']]])->status === 200, 'first 600 KB fit the budget');
    $r = uploads_post($p, ['cv' => ['b.txt' => $fx['big.txt']]]);
    check($r->status === 422 && str_contains($r->body, 'Too many'), 'the second goes over 1 MB a day: ' . $r->body);
    check(uploads_post($p, ['cv' => ['c.txt' => $fx['big.txt']]], [], '198.51.100.4')->status === 200, 'another visitor has their own budget');

    Lou\Settings::update($app, static function (array $s): array {
        $s['plugins']['form-uploads']['settings'] = ['quota_mb' => 1, 'visitor_mb' => 30, 'keep_days' => 90];
        return $s;
    });
    $r = uploads_post($p, ['cv' => ['d.txt' => $fx['big.txt']]], [], '198.51.100.5');
    check($r->status === 422 && str_contains($r->body, 'paused'), 'quota full: ' . $r->body);
    contains(json_encode(Lou\Problems\ProblemLog::for($app)->groups()), 'storage quota is full');
});

test('form uploads: files need the spam checks; a form without a security check takes none', function () {
    $fx = uploads_fixtures();
    [$p, $db, $app] = uploads_setup([], ['captcha' => 'none']);
    $tok = json_decode($p->handle(new Request('GET', ['token' => 'apply']))->body, true);
    $tmp = sys_get_temp_dir() . '/lou-up-' . bin2hex(random_bytes(6));
    copy($fx['ok.pdf'], $tmp);
    $files = ['cv' => ['name' => 'cv.pdf', 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]];
    $r = $p->handle(new Request('POST', [], ['form' => 'apply', 'lang' => 'en', 'email' => 'a@example.com', '_token' => $tok['token']],
        ['accept' => 'application/json', 'host' => 'example.com'], '203.0.113.7', 3000, $files));
    check($r->status === 422 && str_contains($r->body, 'paused'), 'no check, no files: ' . $r->body);
    contains(json_encode(Lou\Problems\ProblemLog::for($app)->groups()), 'no security check');

    [$p] = uploads_setup();
    $tok = json_decode($p->handle(new Request('GET', ['token' => 'apply']))->body, true);
    $r = $p->handle(new Request('POST', [], ['form' => 'apply', 'lang' => 'en', 'email' => 'a@example.com', 'pow' => pow_solve($tok['challenge'])],
        ['accept' => 'application/json', 'host' => 'example.com'], '203.0.113.7', 3000, $files));
    check($r->status === 422 && str_contains($r->body, 'spam check'), 'no token (no JavaScript): refused: ' . $r->body);
});

test('form uploads: PHP dropping an oversized post gets a readable 413, and Forms raises its limit for file fields', function () {
    [$p] = uploads_setup();
    $r = $p->handle(new Request('POST', [], [], ['accept' => 'application/json', 'host' => 'example.com'], '203.0.113.7', 50 * 1048576));
    check($r->status === 413 && str_contains($r->body, 'túl nagyok'), 'in the default language: ' . $r->body);
    $r = $p->handle(new Request('POST', [], ['form' => 'apply'], ['accept' => 'application/json', 'host' => 'example.com'], '203.0.113.7', 1500 * 1024));
    check($r->status !== 413, 'a 1.5 MB post to a form with a 2 MB file field is let through to the checks');
    $r = $p->handle(new Request('POST', [], ['form' => 'contact'], ['accept' => 'application/json', 'host' => 'example.com'], '203.0.113.7', 1500 * 1024));
    check($r->status === 413, 'other forms keep 64 KB');
});

test('form uploads: clean up deletes expired files, keeps the row, and removes files of deleted submissions', function () {
    $fx = uploads_fixtures();
    $now = 1_800_000_000;
    [$p, $db, $app] = uploads_setup(['photo' => 'file|types:images'], ['keep_files_days' => 30], $now);
    check(uploads_post($p, ['cv' => ['cv.pdf' => $fx['ok.pdf']], 'photo' => ['a.png' => $fx['a.png']]])->status === 200, 'stored');
    check(uploads_post($p, ['cv' => ['cv2.pdf' => $fx['ok.pdf']]], [], '198.51.100.9')->status === 200, 'stored');
    $files = new Files($app, $db);
    check($files->keepDays('apply') === 30 && $files->keepDays('contact') === 90, 'per form, else the setting');
    check($files->cleanup($now + 29 * 86400)['expired'] === 0, 'nothing is due yet');
    $res = $files->cleanup($now + 31 * 86400);
    check($res['expired'] === 3 && $files->used() === 0, json_encode($res));
    $row = $files->ofSubmission(1)[0];
    check($row['deleted_at'] !== null && $files->path($row) === null && !is_dir($app->varDir . '/plugins/form-uploads/1'), 'file gone, row kept');

    // keep forever (0), and files of a deleted submission go at once or with the next clean up
    [$p, $db, $app] = uploads_setup([], [], $now);
    Lou\Settings::update($app, static function (array $s): array {
        $s['plugins']['form-uploads']['settings'] = ['keep_days' => 0];
        return $s;
    });
    uploads_post($p, ['cv' => ['cv.pdf' => $fx['ok.pdf']]]);
    uploads_post($p, ['cv' => ['cv.pdf' => $fx['ok.pdf']]], [], '198.51.100.9');
    $files = new Files($app, $db);
    check($files->cleanup($now + 3650 * 86400)['expired'] === 0, 'kept until deleted');
    $db->run('DELETE FROM submissions WHERE id = 1');
    check($files->deleteSubmission(1) === 1 && !is_dir($app->varDir . '/plugins/form-uploads/1'), 'deleted with the submission');
    $db->run('DELETE FROM submissions WHERE id = 2');
    $res = $files->cleanup($now);
    check($res['orphans'] === 1 && !is_dir($app->varDir . '/plugins/form-uploads/2') && (int) $db->run('SELECT COUNT(*) FROM submission_files')->fetchColumn() === 0, json_encode($res));
    touch($app->varDir . '/plugins/form-uploads/.tmp-check', $now);
    Fs::ensureDir($app->varDir . '/plugins/form-uploads/.tmp');
    file_put_contents($app->varDir . '/plugins/form-uploads/.tmp/old', 'x');
    touch($app->varDir . '/plugins/form-uploads/.tmp/old', $now - 7200);
    $files->cleanup($now);
    check(!is_file($app->varDir . '/plugins/form-uploads/.tmp/old'), 'old temp files go');
});

test('form uploads: the plugin is in use while a form has a file field', function () {
    check(UploadsPlugin::usedBy(['apply' => ['fields' => ['cv' => 'file|types:pdf', 'email' => 'email']], 'contact' => ['fields' => ['name' => 'required']]])
        === ['site/config.php (form apply, field cv)'], 'usage');
    check(FileField::iniBytes('8M') === 8388608 && FileField::iniBytes('512K') === 524288 && FileField::iniBytes('1G') === 1073741824 && FileField::iniBytes('') === 0, 'ini sizes');
});

test('form uploads: the submission page lists the files; downloads are safe, audited and for editors; deleting removes them', function () {
    $fx = uploads_fixtures();
    [, $session, $app, $db] = admin_setup();
    Lou\Plugin\Plugins::installSeed($app, 'form-uploads');
    Lou\Plugin\Plugins::forget($app);
    (new Lou\Plugin\Manager($app))->enable('form-uploads');
    $admin = new Lou\Admin\AdminApp($app, $db, $session);
    $html = ['headers' => ['accept' => 'text/html']];
    $id = add_submission($db, 'contact');
    $tmp = sys_get_temp_dir() . '/lou-up-' . bin2hex(random_bytes(6));
    copy($fx['ok.pdf'], $tmp);
    $files = new Files($app, $db);
    [$row] = $files->save($id, 'cv', [['path' => $tmp, 'name' => '<b>Önéletrajz</b>.pdf', 'ext' => 'pdf', 'bytes' => 100, 'uploaded' => false]], time());

    $page = $admin->handle(admin_req('GET', 'submission', [], ['query' => ['id' => $id]] + $html))->body;
    contains($page, '<h2>Files</h2>');
    contains($page, '&lt;b&gt;Önéletrajz&lt;/b&gt;.pdf', 'the name is escaped');
    contains($page, '?r=form-file&amp;id=' . $row['id']);

    $r = $admin->handle(admin_req('GET', 'form-file', [], ['query' => ['id' => $row['id']]] + $html));
    check($r->status === 200 && $r->body === file_get_contents($fx['ok.pdf']), 'the file');
    check($r->headers['Content-Type'] === 'application/pdf' && str_starts_with($r->headers['Content-Disposition'], 'attachment; filename="b-oneletrajz-b.pdf"'), json_encode($r->headers));
    check($r->headers['X-Content-Type-Options'] === 'nosniff' && str_contains($r->headers['Content-Security-Policy'], 'sandbox') && $r->headers['Cache-Control'] === 'private, no-store', 'safe headers');
    check(str_contains((string) $db->run("SELECT detail FROM audit_log WHERE action = 'form-file-download'")->fetchColumn(), 'Önéletrajz'), 'audited');
    $r = $admin->handle(admin_req('GET', 'form-file', [], ['query' => ['id' => $row['id'], 'inline' => '1']] + $html));
    check(str_starts_with($r->headers['Content-Disposition'], 'attachment'), 'only images are shown inline');

    $editor = new Lou\Admin\AdminApp($app, $db, new Lou\Admin\ArraySession(['user' => 'kliens', 'role' => 'editor',
        'sv' => (new Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'), 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
    check($editor->handle(admin_req('GET', 'form-file', [], ['query' => ['id' => $row['id']]] + $html))->status === 200, 'editors download');
    check($editor->handle(admin_req('GET', 'form-uploads', [], $html))->status !== 200, 'the settings page is for admins');

    $page = $admin->handle(admin_req('GET', 'form-uploads', [], $html))->body;
    contains($page, '<h1>Form uploads</h1>');
    $admin->handle(admin_req('POST', 'form-uploads', ['quota_mb' => '200', 'visitor_mb' => '10', 'keep' => 'forever', 'keep_days' => '30']));
    check($files->settings() === ['quota_mb' => 200, 'visitor_mb' => 10, 'keep_days' => 0], json_encode($files->settings()));

    $admin->handle(admin_req('POST', 'delete-submission', ['id' => (string) $id]));
    check($files->ofSubmission($id) === [] && !is_dir($files->dir() . "/$id"), 'files go with the submission');
    check($admin->handle(admin_req('GET', 'form-file', [], ['query' => ['id' => $row['id']]] + $html))->status === 404, 'and can no longer be downloaded');
});

test('form uploads: a form with a file field gets enctype="multipart/form-data" from $v->forms->attrs()', function () {
    $root = install();
    $cfg = require "$root/site/config.php";
    $cfg['forms']['contact']['fields']['cv'] = 'file|types:pdf';
    file_put_contents("$root/site/config.php", '<?php return ' . var_export($cfg, true) . ';');
    $app = new App($root);
    (new Lou\Build\Builder($app))->build();
    $html = (string) file_get_contents($app->outputDir() . '/kapcsolat/index.html');
    check(preg_match('~<form[^>]*enctype="multipart/form-data"~', $html) === 1, 'multipart');
    check(!str_contains((string) file_get_contents($app->outputDir() . '/index.html'), 'multipart'), 'not on the other forms');
});
