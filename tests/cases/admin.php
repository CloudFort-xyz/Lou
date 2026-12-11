<?php

declare(strict_types=1);

use Lou\Admin\AdminApp;
use Lou\Admin\ArraySession;
use Lou\Admin\NativeSession;
use Lou\Admin\Previews;
use Lou\Admin\Users;
use Lou\App;
use Lou\Backup\Backup;
use Lou\Build\Builder;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\LouException;
use Lou\Support\Fs;

/** @return array{0: AdminApp, 1: ArraySession, 2: App, 3: Database} */
function admin_setup(string $role = 'admin', bool $loggedIn = true, ?int $now = null): array
{
    $root = install();
    $app = new App($root);
    (new Builder($app))->build();
    (new Users($app->varDir . '/users.json'))->add('bence', 'correct horse battery', 'admin');
    (new Users($app->varDir . '/users.json'))->add('kliens', 'kliens-jelszo-12', 'editor');
    $t = $now ?? time();
    $me = $role === 'admin' ? 'bence' : 'kliens';
    $session = new ArraySession($loggedIn ? ['user' => $me, 'role' => $role, 'sv' => (new Users($app->varDir . '/users.json'))->sessionVersion($me),
        'started' => $t, 'seen' => $t, 'csrf' => 'tok'] : []);
    $db = new Database($app->databaseFile());
    return [new AdminApp($app, $db, $session, $now), $session, $app, $db];
}

function admin_req(string $method, string $route, array $post = [], array $extra = [], array $files = []): Request
{
    $headers = ($extra['headers'] ?? []) + ['host' => 'example.com', 'accept' => 'application/json'];
    if ($method === 'POST' && !array_key_exists('_csrf', $post) && !isset($extra['nocsrf'])) {
        $post['_csrf'] = 'tok';
    }
    return new Request($method, ['r' => $route] + ($extra['query'] ?? []), $post, $headers, '203.0.113.9', 0, $files, https: true);
}

/** Where a user's draft lives (edits land there, not in site/). */
function draft_site(App $app, string $user = 'bence'): string
{
    return \Lou\Content\Workspace::draft($app, "user:$user")->siteDir();
}

/** Submit the user's draft to staging and publish it. */
function submit_and_publish(\Lou\Admin\AdminApp $admin, App $app, string $summary = ''): \Lou\Http\Response
{
    $admin->handle(admin_req('POST', 'submit', ['summary' => $summary]));
    $rev = (string) (\Lou\Content\Workspace::staging($app)->exists() ? \Lou\Content\Workspace::staging($app)->meta()['rev'] : '');
    return $admin->handle(admin_req('POST', 'publish', ['rev' => $rev], ['headers' => ['accept' => 'text/html']]));
}

function body(\Lou\Http\Response $r): array
{
    return json_decode($r->body, true) ?? [];
}

test('admin: login checks the password, regenerates the session and rate-limits', function () {
    [$admin, $session] = admin_setup(loggedIn: false);
    $r = $admin->handle(admin_req('POST', 'login', ['user' => 'bence', 'password' => 'nope'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 401 && $session->get('user') === null, 'wrong password must fail');
    $r = $admin->handle(admin_req('POST', 'login', ['user' => 'Bence', 'password' => 'correct horse battery']));
    check($r->status === 303 && $session->get('user') === 'bence' && $session->get('role') === 'admin', 'login failed');
    check($session->regenerated === 1 && strlen((string) $session->get('csrf')) === 64, 'session must be regenerated with a fresh CSRF token');

    [$admin2] = admin_setup(loggedIn: false);
    for ($i = 0; $i < 10; $i++) {
        $admin2->handle(admin_req('POST', 'login', ['user' => 'bence', 'password' => 'x']));
    }
    $r = $admin2->handle(admin_req('POST', 'login', ['user' => 'bence', 'password' => 'correct horse battery']));
    check($r->status === 429, 'login must be rate limited after 10 failures, got ' . $r->status);

    // the window is an hour: 10 failures 50 minutes ago still block, 70 minutes ago they don't
    [$admin3, , , $db3] = admin_setup(loggedIn: false);
    $key = 'login|' . substr(hash('sha256', '203.0.113.9'), 0, 32);
    for ($i = 0; $i < 10; $i++) {
        $db3->run('INSERT INTO rate_limits (key, ts) VALUES (?, ?)', [$key, time() - 3000]);
    }
    check($admin3->handle(admin_req('POST', 'login', ['user' => 'bence', 'password' => 'correct horse battery']))->status === 429, 'failures within the hour count');
    $db3->run('UPDATE rate_limits SET ts = ?', [time() - 4200]);
    check($admin3->handle(admin_req('POST', 'login', ['user' => 'bence', 'password' => 'correct horse battery']))->status === 303, 'older failures expire');
});

test('admin: requires login, CSRF, same origin and the right role', function () {
    [$anon] = admin_setup(loggedIn: false);
    check($anon->handle(admin_req('GET', 'pages', [], ['headers' => ['accept' => 'text/html']]))->status === 303, 'redirect to login');
    check($anon->handle(admin_req('POST', 'save'))->status === 401, 'JSON 401 for XHR');

    [$admin] = admin_setup();
    check($admin->handle(admin_req('POST', 'save', ['_csrf' => 'bad']))->status === 403, 'bad CSRF');
    check($admin->handle(admin_req('POST', 'save', [], ['headers' => ['origin' => 'https://evil.example']]))->status === 403, 'cross-origin');
    check($admin->handle(admin_req('GET', 'nope'))->status === 404, 'unknown route');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'builds'))->status === 403, 'editors cannot see builds');
    check($editor->handle(admin_req('GET', 'submissions'))->status === 200, 'editors can see submissions');
});

test('admin: the session cookie survives links opened from other sites (SameSite=Lax, not Strict)', function () {
    check(NativeSession::SAMESITE === 'Lax', 'a Strict cookie is dropped on cross-site links, so PHP starts a new session and signs the person out');
    contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/NativeSession.php'), "'samesite' => self::SAMESITE");
});

test('admin: sessions expire after inactivity', function () {
    $t = 1_800_000_000;
    [$admin, $session] = admin_setup(now: $t);
    $session->set('seen', $t - 7201);
    check($admin->handle(admin_req('GET', 'pages', [], ['headers' => ['accept' => 'text/html']]))->status === 303, 'idle session must expire');
});

test('admin: list items can be duplicated, moved and deleted, in every language at once', function () {
    [$admin, , $app] = admin_setup();
    $item = fn (string $path, string $action, string $lang = 'en') => $admin->handle(admin_req('POST', 'item', ['page' => 'home', 'lang' => $lang, 'item' => $path, 'action' => $action]));
    $titles = fn (string $lang) => array_column(Fs::readJson(draft_site($app) . "/content/pages/home/$lang.json")['fields']['features'], 'title');
    $huBefore = array_column(Fs::readJson("{$app->siteDir}/content/pages/home/hu.json")['fields']['features'], 'title');

    $r = $item('features.1', 'duplicate');
    check($r->status === 200 && body($r)['item'] === 'features.2' && body($r)['skipped'] === [], $r->body);
    check($titles('en') === ['Fast', 'Secure', 'Secure', 'Convenient'], implode(',', $titles('en')));
    check($titles('hu') === [$huBefore[0], $huBefore[1], $huBefore[1], $huBefore[2]], 'each language duplicates its own item');
    check(body($r)['history']['undo'] === 'Duplicate', 'undo offered: ' . $r->body);

    $r = $item('features.0', 'down');
    check(body($r)['item'] === 'features.1' && $titles('en') === ['Secure', 'Fast', 'Secure', 'Convenient'], implode(',', $titles('en')));
    check($titles('hu')[1] === $huBefore[0], 'moved in hu too');
    $item('features.3', 'up');
    check($titles('en') === ['Secure', 'Fast', 'Convenient', 'Secure'], implode(',', $titles('en')));
    $r = $item('features.2', 'delete');
    check(body($r)['item'] === 'features.2' && $titles('en') === ['Secure', 'Fast', 'Secure'], implode(',', $titles('en')));

    check($item('features.0', 'up')->status === 422, 'first item cannot move up');
    check($item('features.2', 'down')->status === 422, 'last item cannot move down');
    check($item('hero.title', 'duplicate')->status === 422, 'not a list item');
    check($item('hero.0', 'duplicate')->status === 422, 'hero is not a list');
    check($item('features.9', 'delete')->status === 422, 'no such item');
    check($item('features.0', 'explode')->status === 422, 'unknown action');
    check($item('features.0', 'duplicate', 'xx')->status === 422, 'unknown language');

    $item('features.0', 'delete');
    $item('features.0', 'delete');
    $r = $item('features.0', 'delete');
    check($r->status === 422 && str_contains(body($r)['message'] ?? '', 'last item'), 'the last item stays: ' . $r->body);

    // a language whose list differs is left alone and reported
    editJson(draft_site($app) . '/content/pages/home/hu.json', function ($d) { $d['fields']['features'][] = ['title' => 'Extra', 'text' => '']; return $d; });
    $r = $item('features.0', 'duplicate');
    check(body($r)['skipped'] === ['hu'] && count($titles('en')) === 2 && count($titles('hu')) === 2, $r->body);
    check(count(Fs::readJson("{$app->siteDir}/content/pages/home/en.json")['fields']['features']) === 3, 'site/ untouched: edits stay in the draft');
});

test('admin: list items are marked for the editor only in edit previews', function () {
    [$admin, , $app] = admin_setup();
    $token = (new Previews($app))->editor('user:bence', true);
    contains(file_get_contents($app->outputDir() . "/_lou/p/$token/en/index.html"), 'data-lou-item="features.1"');
    check(!str_contains(file_get_contents($app->outputDir() . '/en/index.html'), 'data-lou-item'), 'live HTML has no item markers');
    $v = new \Lou\View(\Lou\Content\Site::load($app), \Lou\Content\Site::load($app)->page('home', 'en'), \Lou\View::MODE_EDIT);
    try {
        $v->item('features');
        check(false, 'a path without an index must be rejected');
    } catch (LouException) {
    }
});

test('admin: undo and redo step through editor changes per page and survive a reload', function () {
    [$admin, , $app] = admin_setup();
    $save = fn (string $value) => $admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'hu', 'field' => 'hero.title', 'type' => 'text', 'value' => $value]));
    $title = fn () => Fs::readJson(\Lou\Content\Workspace::draft($app, 'user:bence')->app()->siteDir . '/content/pages/about/hu.json')['fields']['hero']['title'];
    $original = $title();
    $save('Egy');
    $r = $save('Kettő');
    check(body($r)['history'] === ['undo' => 'Text edit', 'redo' => null], $r->body);

    $undo = fn (string $page = 'about') => $admin->handle(admin_req('POST', 'undo', ['page' => $page, 'lang' => 'hu']));
    $redo = fn () => $admin->handle(admin_req('POST', 'redo', ['page' => 'about', 'lang' => 'hu']));
    check($undo('contact')->status === 422, 'other pages have nothing to undo');
    $r = $undo();
    check($r->status === 200 && $title() === 'Egy' && body($r)['done']['label'] === 'Text edit' && body($r)['history']['redo'] === 'Text edit', $r->body);
    $undo();
    check($title() === $original, 'back to the original');
    check(!\Lou\Content\Workspace::draft($app, 'user:bence')->hasChanges(), 'a draft with nothing left is discarded');
    $r = $undo();
    check($r->status === 422, 'nothing left to undo');
    $redo();
    check($title() === 'Egy', 'redo');

    // the editor screen shows the state after a reload
    $r = $admin->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'about', 'lang' => 'hu'], 'headers' => ['accept' => 'text/html']]));
    contains($r->body, 'id="undo" data-label="Text edit"');
    contains($r->body, 'id="redo" data-label="Text edit"');

    // a new edit clears redo
    $save('Három');
    check(body($admin->handle(admin_req('POST', 'redo', ['page' => 'about', 'lang' => 'hu'])))['ok'] === false, 'redo cleared by a new edit');

    // never overwrites a change made elsewhere since
    editJson(draft_site($app) . '/content/pages/about/hu.json', function ($d) { $d['fields']['hero']['title'] = 'Asszisztens'; return $d; });
    $r = $undo();
    check($r->status === 422 && str_contains(body($r)['message'], 'changed since') && $title() === 'Asszisztens', $r->body);

    // item actions undo in every language at once
    $admin->handle(admin_req('POST', 'item', ['page' => 'home', 'lang' => 'en', 'item' => 'features.0', 'action' => 'delete']));
    $undo('home');
    foreach (['hu', 'en'] as $l) {
        check(count(Fs::readJson(\Lou\Content\Workspace::draft($app, 'user:bence')->app()->siteDir . "/content/pages/home/$l.json")['fields']['features']) === 3, "undo restored $l");
    }
});

test('admin: saving text and rich text updates content and the editor preview', function () {
    [$admin, , $app] = admin_setup();
    $r = $admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'hu', 'field' => 'hero.title', 'type' => 'text', 'value' => "Új <b>cím</b>\n"]));
    check($r->status === 200 && body($r)['ok'] && body($r)['draft'] === true, $r->body);
    $data = Fs::readJson(draft_site($app) . "/content/pages/about/hu.json");
    check($data['fields']['hero']['title'] === 'Új cím', 'tags stripped: ' . $data['fields']['hero']['title']);

    $admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'hu', 'field' => 'body', 'type' => 'html', 'value' => '<p onclick="x()">Hi <script>alert(1)</script><strong>ok</strong></p>']));
    $body = Fs::readJson(draft_site($app) . "/content/pages/about/hu.json")['fields']['body'];
    check($body === '<p>Hi <strong>ok</strong></p>', "sanitised: $body");

    $token = (new Previews($app))->editor('user:bence');
    $html = file_get_contents($app->outputDir() . "/_lou/p/$token/rolunk/index.html");
    contains($html, 'Új cím', 'editor preview rebuilt');
    contains($html, '/_lou/editor.js');
    contains($html, 'data-page="about" data-lang="hu"');
    contains($html, 'href="/_lou/p/' . $token . '/en/about-us/"', 'preview links stay inside the preview');
    check(!str_contains(file_get_contents($app->outputDir() . '/rolunk/index.html'), 'Új cím'), 'live site unchanged until publish');
    check(!str_contains(file_get_contents("{$app->siteDir}/content/pages/about/hu.json"), 'Új cím'), 'site/ unchanged: edits stay in the draft');
});

test('admin: field writes are confined to the content structure', function () {
    [$admin] = admin_setup();
    $bad = [
        ['field' => '../../config', 'type' => 'text'],
        ['field' => 'hero.image', 'type' => 'text', 'page' => 'home'],   // image → text not allowed
        ['field' => 'hero.title.x', 'type' => 'text'],                  // text → object not allowed
        ['field' => 'body', 'type' => 'php'],
    ];
    foreach ($bad as $b) {
        $r = $admin->handle(admin_req('POST', 'save', $b + ['page' => 'about', 'lang' => 'hu', 'value' => 'x']));
        check($r->status === 422, 'should reject ' . json_encode($b) . ': ' . $r->status);
    }
    check($admin->handle(admin_req('POST', 'save', ['page' => '../x', 'lang' => 'hu', 'field' => 'a', 'value' => 'x']))->status === 422, 'bad page id');
});

test('admin: page settings, slug changes only for admins, duplicates reverted', function () {
    [$admin, , $app] = admin_setup();
    $r = $admin->handle(admin_req('POST', 'meta', ['page' => 'about', 'lang' => 'hu', 'title' => 'Cégünk', 'menu_label' => 'Rólunk', 'slug' => 'cegunk']));
    check(body($r)['path'] === '/cegunk/', $r->body);
    $before = file_get_contents(draft_site($app) . "/content/pages/about/hu.json");
    $r = $admin->handle(admin_req('POST', 'meta', ['page' => 'about', 'lang' => 'hu', 'slug' => 'kapcsolat']));
    check($r->status === 422, 'duplicate URL must be rejected');
    check(file_get_contents(draft_site($app) . "/content/pages/about/hu.json") === $before, 'file must be reverted');

    [$editor, , $app2] = admin_setup('editor');
    $editor->handle(admin_req('POST', 'meta', ['page' => 'about', 'lang' => 'hu', 'title' => 'X', 'slug' => 'hacked']));
    $d = Fs::readJson(draft_site($app2, 'kliens') . "/content/pages/about/hu.json");
    check($d['title'] === 'X' && $d['slug'] === 'rolunk', 'editors may change the title but not the slug');
});

test('admin: image upload is re-encoded, resized and stored as WebP', function () {
    [$admin, , $app] = admin_setup();
    $src = sys_get_temp_dir() . '/lou-up-' . bin2hex(random_bytes(3)) . '.png';
    $img = imagecreatetruecolor(3000, 1000);
    imagepng($img, $src);
    $r = $admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'alt' => 'Wide <b>image</b>'], [],
        ['file' => ['name' => 'Széles kép.PNG', 'tmp_name' => $src, 'error' => UPLOAD_ERR_OK, 'size' => filesize($src)]]));
    check($r->status === 200, $r->body);
    $field = Fs::readJson(draft_site($app) . "/content/pages/home/en.json")['fields']['hero']['image'];
    check(preg_match('#^/assets/uploads/\d{4}/szeles-kep-[a-f0-9]{8}\.webp$#', $field['src']) === 1, $field['src']);
    check($field['width'] === 1920 && $field['height'] === 640 && $field['alt'] === 'Wide image', json_encode($field));
    check(getimagesize(draft_site($app) . $field['src'])[2] === IMAGETYPE_WEBP, 'not a WebP');

    $fake = sys_get_temp_dir() . '/lou-up-' . bin2hex(random_bytes(3)) . '.jpg';
    file_put_contents($fake, '<?php echo "pwned";');
    $r = $admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image'], [],
        ['file' => ['name' => 'x.jpg', 'tmp_name' => $fake, 'error' => UPLOAD_ERR_OK, 'size' => 20]]));
    check($r->status === 422, 'non-images must be rejected');

    // alt text only
    $admin->handle(admin_req('POST', 'image', ['page' => 'home', 'lang' => 'en', 'field' => 'hero.image', 'alt' => 'New alt']));
    $f2 = Fs::readJson(draft_site($app) . "/content/pages/home/en.json")['fields']['hero']['image'];
    check($f2['alt'] === 'New alt' && $f2['src'] === $field['src'], 'alt-only update');
});

test('admin: publish updates the live site, previews survive it, share links are plain', function () {
    [$admin, , $app] = admin_setup();
    $admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'hu', 'field' => 'hero.title', 'type' => 'text', 'value' => 'Publikált']));
    $share = body($admin->handle(admin_req('POST', 'share', ['days' => '3'])));
    check($share['ok'] && preg_match('#^https://example\.com/_lou/p/[a-f0-9]{32}/$#', $share['url']) === 1, json_encode($share));
    $token = basename(parse_url($share['url'], PHP_URL_PATH));
    $shared = file_get_contents($app->outputDir() . "/_lou/p/$token/rolunk/index.html");
    check(!str_contains($shared, 'editor.js') && !str_contains($shared, 'data-lou-field'), 'share links must not include the editor');
    contains($shared, 'Publikált');

    $r = submit_and_publish($admin, $app, 'New title');
    check($r->status === 200, 'publish failed: ' . strip_tags($r->body));
    contains(file_get_contents($app->outputDir() . '/rolunk/index.html'), 'Publikált');
    check(is_file($app->outputDir() . "/_lou/p/$token/rolunk/index.html"), 'previews must survive publishing');
    check($admin->unpublished() === false, 'nothing unpublished after publish');
});

test('admin: rollback puts the previous build back', function () {
    [$admin, , $app] = admin_setup();
    $admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'hu', 'field' => 'hero.title', 'type' => 'text', 'value' => 'Új verzió']));
    submit_and_publish($admin, $app);
    contains(file_get_contents($app->outputDir() . '/rolunk/index.html'), 'Új verzió');
    $build = basename(glob($app->varDir . '/builds/before-*')[0]);
    $admin->handle(admin_req('POST', 'rollback', ['build' => $build]));
    check(!str_contains(file_get_contents($app->outputDir() . '/rolunk/index.html'), 'Új verzió'), 'old build expected');
    check($admin->handle(admin_req('POST', 'rollback', ['build' => '../../etc']))->status === 422, 'bad build name');
});

test('admin: submissions export, deletion and redirect management', function () {
    [$admin, , $app, $db] = admin_setup();
    $db->run("INSERT INTO submissions (form, lang, data, status, created_at) VALUES ('contact', 'hu', ?, 'ok', '2026-01-01T00:00:00Z')",
        [json_encode(['name' => '=HYPERLINK("x")', 'email' => 'a@b.hu'])]);
    $csv = $admin->handle(admin_req('GET', 'export'));
    contains($csv->body, "'=HYPERLINK", 'formulas must be neutralised');
    check(str_starts_with($csv->body, "\xEF\xBB\xBF"), 'UTF-8 BOM for Excel');
    check($admin->handle(admin_req('GET', 'submission', [], ['query' => ['id' => 1], 'headers' => ['accept' => 'text/html']]))->status === 200, 'detail');
    $admin->handle(admin_req('POST', 'delete-submission', ['id' => '1']));
    check((int) $db->run('SELECT COUNT(*) FROM submissions')->fetchColumn() === 0, 'deleted');

    $admin->handle(admin_req('POST', 'redirect', ['from' => '/regi-oldal/', 'action' => 'page', 'target' => 'contact|hu']));
    $admin->handle(admin_req('POST', 'redirect', ['from' => '/megszunt/', 'action' => '410']));
    $entries = Fs::readJson("{$app->siteDir}/redirects.json");
    check(count($entries) === 2, json_encode($entries));
    (new Builder($app))->build();
    $ht = file_get_contents($app->outputDir() . '/.htaccess');
    contains($ht, 'RedirectMatch 301 "^/regi\-oldal/?$" "/kapcsolat/"');
    contains($ht, 'RedirectMatch 410 "^/megszunt/?$"');

    // a line break or quote would end the RedirectMatch line and add a directive to .htaccess; ".." would escape the build
    foreach ([['from' => "/x\nOptions +Indexes", 'action' => '410'], ['from' => "/x/\n", 'action' => '410'], ['from' => '/../../x', 'action' => '410'],
              ['from' => '/y', 'action' => 'url', 'url' => "https://e.example/\"\nAddHandler application/x-httpd-php .css\n#"]] as $bad) {
        $r = $admin->handle(admin_req('POST', 'redirect', $bad, ['headers' => ['accept' => 'text/html']]));
        check($r->status === 200 && str_contains($r->body, 'Error'), 'refused: ' . json_encode($bad));
    }
    check(count(Fs::readJson("{$app->siteDir}/redirects.json")) === 2, 'nothing unsafe was saved');
});

test('admin: every screen renders', function () {
    [$admin] = admin_setup();
    foreach (['pages', 'submissions', 'builds', 'backups', 'redirects', 'review', 'history', 'assistants'] as $r) {
        $res = $admin->handle(admin_req('GET', $r, [], ['headers' => ['accept' => 'text/html']]));
        check($res->status === 200, "$r: {$res->status}");
        contains($res->headers['Content-Security-Policy'], "script-src 'self'");
    }
    $res = $admin->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'about', 'lang' => 'en'], 'headers' => ['accept' => 'text/html']]));
    check($res->status === 200, 'edit');
    contains($res->body, 'src="/_lou/p/');
    contains($res->body, '/en/about-us/"');
});

test('admin: users need strong-enough passwords and valid roles', function () {
    $u = new Users(sys_get_temp_dir() . '/lou-users-' . bin2hex(random_bytes(3)) . '.json');
    foreach ([['a', 'long-enough-pw', 'editor'], ['bence', 'short', 'editor'], ['bence', 'long-enough-pw', 'root']] as [$n, $p, $r]) {
        try {
            $u->add($n, $p, $r);
            check(false, "should reject $n/$r");
        } catch (LouException) {
        }
    }
    $u->add('bence', 'long-enough-pw', 'admin');
    check($u->verify('BENCE', 'long-enough-pw') === 'admin' && $u->verify('bence', 'wrong') === null && $u->verify('nobody', 'x') === null, 'verify');
});

test('admin: web server policy for admin.php matches the admin policy, so previews can be framed', function () {
    $root = install();
    (new Builder(new App($root)))->build();
    $htaccess = file_get_contents("$root/public/_lou/.htaccess");
    contains($htaccess, '<FilesMatch "^(admin|oauth)\\.php$">');
    contains($htaccess, 'Header always set Content-Security-Policy "' . AdminApp::CSP_CAPTCHA . '"');
    contains(AdminApp::CSP, "frame-src 'self'");
});

test('admin: with the example base_url, links Lou hands out use the request host, and a banner says so', function () {
    [$admin, , $app] = admin_setup();
    check(!$app->baseUrlConfigured(), 'example.com is not configured');
    $r = $admin->handle(admin_req('POST', 'share', ['path' => '/'], ['headers' => ['host' => 'lou.cloudfort.xyz']]));
    $share = json_decode($r->body, true);
    check(str_starts_with($share['url'], 'https://lou.cloudfort.xyz/_lou/p/'), $r->body);
    $page = $admin->handle(admin_req('GET', 'pages', [], ['headers' => ['accept' => 'text/html']]));
    contains($page->body, 'The site address is not set');
    contains($page->body, '?r=settings');
    check(App::class && (new Lou\Http\Request('GET', headers: ['host' => 'evil.test/x']))->origin() === '', 'malformed host is ignored');
});

test('admin: settings saves base_url, rebuilds the sitemap with it, and is admin-only', function () {
    [$admin, $session, $app, $db] = admin_setup();
    $r = $admin->handle(admin_req('POST', 'settings', ['base_url' => 'not a url']));
    check($r->status >= 400, 'invalid address rejected');
    $r = $admin->handle(admin_req('POST', 'settings', ['base_url' => 'https://lou.cloudfort.xyz/']));
    check($r->status === 303, $r->body);
    check(array_diff_key(Fs::readJson($app->varDir . '/settings.json'), ['plugins' => 1, 'plugins_seen' => 1]) === ['base_url' => 'https://lou.cloudfort.xyz'], 'saved without trailing slash');
    $fresh = new App($app->root);
    check($fresh->baseUrlConfigured() && $fresh->config['base_url'] === 'https://lou.cloudfort.xyz', 'overrides site/config.php');
    contains(file_get_contents($fresh->outputDir() . '/sitemap.xml'), 'https://lou.cloudfort.xyz/');
    $page = (new AdminApp($fresh, $db, $session))->handle(admin_req('GET', 'pages', [], ['headers' => ['accept' => 'text/html']]));
    check(!str_contains($page->body, 'The site address is not set'), 'banner gone on the next request');

    [$editor] = admin_setup('editor');
    $r = $editor->handle(admin_req('POST', 'settings', ['base_url' => 'https://x.hu']));
    check($r->status === 403, "editor got {$r->status}");
});

test('admin: moving the endpoint folder rebuilds the site there and redirects to the new admin', function () {
    [$admin, $session, $app, $db] = admin_setup();
    (new Builder($app))->build();
    check(is_file($app->outputDir() . '/_lou/admin.php'), 'old installs keep /_lou/ until moved');
    $r = $admin->handle(admin_req('POST', 'endpoint-dir', ['endpoint_dir' => '../x']));
    check($r->status >= 400, 'bad folder name refused');
    $r = $admin->handle(admin_req('POST', 'endpoint-dir', ['endpoint_dir' => '_app']));
    check($r->status === 303 && str_starts_with((string) $r->headers['Location'], '/_app/admin.php?r=settings'), (string) ($r->headers['Location'] ?? $r->body));
    check(Fs::readJson($app->varDir . '/settings.json')['endpoint_dir'] === '_app', 'saved');
    check(is_file($app->outputDir() . '/_app/admin.php') && !is_dir($app->outputDir() . '/_lou'), 'site rebuilt with the new folder only');
    $fresh = new App($app->root);
    $page = (new AdminApp($fresh, $db, $session))->handle(admin_req('GET', 'settings', [], ['headers' => ['accept' => 'text/html']]));
    contains($page->body, 'href="/_app/admin.css"');
    contains($page->body, 'action="/_app/admin.php?r=endpoint-dir"');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('POST', 'endpoint-dir', ['endpoint_dir' => 'zz']))->status === 403, 'admin-only');
});

test('admin: the dashboard is the start screen and the side menu follows the role', function () {
    [$admin, , $app, $db] = admin_setup();
    $db->run("INSERT INTO submissions (form, lang, data, status, created_at) VALUES ('contact', 'hu', ?, 'ok', ?)",
        [json_encode(['name' => 'Kiss <Anna>', 'email' => 'anna@example.hu']), gmdate('Y-m-d H:i:s')]);
    $r = $admin->handle(new Request('GET', [], [], ['host' => 'example.com', 'accept' => 'text/html'], '203.0.113.9', https: true));
    check($r->status === 200, "dashboard got {$r->status}");
    contains($r->body, '<h1>Dashboard</h1>');
    contains($r->body, 'Kiss &lt;Anna&gt;', 'latest submissions are listed, escaped');
    contains($r->body, '<strong>1</strong> form submission');
    contains($r->body, 'href="/_lou/admin.php?r=dashboard" aria-current="page"', 'dashboard is the current menu item');
    contains($r->body, '?r=settings', 'admins see the admin-only menu');

    [$editor] = admin_setup('editor');
    $r = $editor->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 200 && !str_contains($r->body, '?r=backups') && !str_contains($r->body, '?r=assistants'), 'editors do not see admin-only items');
    contains($r->body, 'href="/_lou/admin.php?r=dashboard" aria-current="page"');
});

test('admin: every screen renders inside the shell without inline styles or scripts', function () {
    [$admin, , $app] = admin_setup();
    $admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'hu', 'field' => 'hero.title', 'type' => 'text', 'value' => 'Shell']));
    foreach (['dashboard', 'pages', 'review', 'history', 'submissions', 'assistants', 'redirects', 'builds', 'backups', 'settings', 'email', 'search-engines', 'share-links'] as $route) {
        $r = $admin->handle(admin_req('GET', $route, [], ['headers' => ['accept' => 'text/html']]));
        check($r->status === 200, "$route got {$r->status}");
        contains($r->body, 'class="sidebar"', "$route: no side menu");
        contains($r->body, 'class="topbar-status"', "$route: the draft indicator is missing");
        check(!preg_match('/\sstyle=|<style|<script(?![^>]*\ssrc=)/i', $r->body), "$route has inline style or script (the CSP blocks them)");
    }
    $login = admin_setup(loggedIn: false)[0]->handle(admin_req('GET', 'login', [], ['headers' => ['accept' => 'text/html']]));
    check(!str_contains($login->body, 'class="sidebar"'), 'no menu on the login screen');
});

test('admin: the logo is the tab icon, in the top bar and on the sign-in screen', function () {
    check(is_file(dirname(__DIR__, 2) . '/stubs/_lou/icon.svg'), 'the icon ships with the endpoint stubs');
    check(!str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/icon.svg'), '<script'), 'the icon is a plain drawing');
    [$admin] = admin_setup();
    $r = $admin->handle(admin_req('GET', 'dashboard', [], ['headers' => ['accept' => 'text/html']]));
    contains($r->body, '<link rel="icon" href="/_lou/icon.svg" type="image/svg+xml">', 'tab icon');
    check((bool) preg_match('#class="topbar-brand"[^>]*><img class="brand-icon" src="/_lou/icon.svg" alt=""[^>]*><svg class="brand-word"[^>]*aria-label="Lou"#', $r->body), 'icon and wordmark in the top bar');
    $login = admin_setup(loggedIn: false)[0]->handle(admin_req('GET', 'login', [], ['headers' => ['accept' => 'text/html']]));
    contains($login->body, '<p class="login-brand"><img class="brand-icon" src="/_lou/icon.svg"', 'logo on the sign-in screen');
    contains($login->body, 'aria-label="Lou"', 'the wordmark has a text name');
});

test('admin: SMTP settings are stored owner-only, the password is never shown and empty keeps it', function () {
    [$admin, , $app] = admin_setup();
    file_put_contents($app->envFile(), "<?php return ['smtp' => ['host' => 'old.example.hu', 'pass' => 'from-env']];");
    $html = fn () => $admin->handle(admin_req('GET', 'email', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($html(), 'value="old.example.hu"');
    check(!str_contains($admin->handle(admin_req('GET', 'settings', [], ['headers' => ['accept' => 'text/html']]))->body, 'id="email"'), 'email has its own Settings sub-page');
    contains($html(), 'Currently read from <code>.env.php</code>');
    check(!str_contains($html(), 'from-env'), 'the .env.php password must not be echoed');

    $post = ['transport' => 'smtp', 'from' => 'web@pelda.hu', 'from_name' => "Példa\r\nBcc: x@evil.test", 'host' => 'Mail.Pelda.hu',
        'port' => '465', 'secure' => 'ssl', 'user' => 'web@pelda.hu', 'pass' => ' s3cret pass '];
    $r = $admin->handle(admin_req('POST', 'mail-settings', $post));
    check($r->status === 303 && str_ends_with((string) $r->headers['Location'], '?r=email&mail-saved=1'), 'saving returns to the Email page');
    $secrets = Fs::readJson($app->secretsFile());
    check($secrets['smtp'] === ['host' => 'mail.pelda.hu', 'port' => 465, 'user' => 'web@pelda.hu', 'pass' => ' s3cret pass ', 'secure' => 'ssl'], json_encode($secrets));
    check((fileperms($app->secretsFile()) & 0777) === 0600, 'secrets.json must be 0600, got ' . decoct(fileperms($app->secretsFile()) & 0777));
    check(!str_contains(file_get_contents($app->varDir . '/settings.json'), 's3cret'), 'no password in settings.json');

    $fresh = new App($app->root);
    check($fresh->config['mail']['from'] === 'web@pelda.hu' && $fresh->config['mail']['from_name'] === 'Példa Bcc: x@evil.test', json_encode($fresh->config['mail']));
    check(($fresh->config['mail']['transport'] ?? '') === 'smtp', 'transport overrides site/config.php');
    check(\Lou\Env::load($fresh)->get('smtp.host') === 'mail.pelda.hu', 'the admin values win over .env.php');
    $page = (new AdminApp($fresh, new Database($fresh->databaseFile()), new ArraySession(['user' => 'bence', 'sv' => (new \Lou\Admin\Users($fresh->varDir . '/users.json'))->sessionVersion('bence'), 'role' => 'admin', 'started' => time(), 'seen' => time(), 'csrf' => 'tok'])))
        ->handle(admin_req('GET', 'email', [], ['headers' => ['accept' => 'text/html']]))->body;
    check(!str_contains($page, 's3cret'), 'the saved password must never be echoed');
    contains($page, 'Saved. Leave empty to keep it');

    $admin->handle(admin_req('POST', 'mail-settings', ['pass' => ''] + $post));
    check(Fs::readJson($app->secretsFile())['smtp']['pass'] === ' s3cret pass ', 'empty password keeps the stored one');
    $admin->handle(admin_req('POST', 'mail-settings', ['pass' => '', 'clear_pass' => '1'] + $post));
    check(Fs::readJson($app->secretsFile())['smtp']['pass'] === '', 'the password can be removed');

    foreach ([['host' => 'mail.pelda.hu/x'], ['port' => '0'], ['secure' => 'starttls'], ['from' => 'nope'], ['transport' => 'sendmail']] as $bad) {
        check($admin->handle(admin_req('POST', 'mail-settings', $bad + $post))->status === 422, 'rejected: ' . json_encode($bad));
    }
    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('POST', 'mail-settings', $post))->status === 403, 'admins only');
    check($editor->handle(admin_req('POST', 'mail-test', ['to' => 'a@b.hu']))->status === 403, 'admins only');
});

test('admin: the sender address is optional while emails only go to the log file', function () {
    [$admin, , $app] = admin_setup();
    $html = fn () => $admin->handle(admin_req('GET', 'email', [], ['headers' => ['accept' => 'text/html']]))->body;
    $post = ['transport' => 'log', 'from' => '', 'from_name' => 'Example Ltd.', 'host' => '', 'port' => '587', 'secure' => 'tls', 'user' => '', 'pass' => ''];

    $r = $admin->handle(admin_req('POST', 'mail-settings', $post));
    check($r->status === 303, 'log mode saves without a sender address');
    $saved = Fs::readJson($app->varDir . '/settings.json')['mail'];
    check($saved === ['transport' => 'log', 'from_name' => 'Example Ltd.'], 'an empty sender is left out, so site/config.php still applies: ' . json_encode($saved));
    check(preg_match('/<input type="email" name="from" id="mail-from"(?![^>]*required)[^>]*>/', $html()) === 1, 'no required attribute in log mode');
    contains((string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.js'), "from.required = transport.value !== 'log'");

    check($admin->handle(admin_req('POST', 'mail-settings', ['from' => 'nope'] + $post))->status === 422, 'a sender that is given must still be valid');
    check($admin->handle(admin_req('POST', 'mail-settings', ['transport' => 'smtp', 'host' => 'mail.example.com'] + $post))->status === 422,
        'SMTP still needs a sender address');
    $admin->handle(admin_req('POST', 'mail-settings', ['transport' => 'smtp', 'host' => 'mail.example.com', 'from' => 'web@example.com'] + $post));
    $page = (new AdminApp(new App($app->root), new Database($app->databaseFile()), new ArraySession(['user' => 'bence', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('bence'), 'role' => 'admin', 'started' => time(), 'seen' => time(), 'csrf' => 'tok'])))
        ->handle(admin_req('GET', 'email', [], ['headers' => ['accept' => 'text/html']]))->body;
    check(preg_match('/<input type="email" name="from" id="mail-from"[^>]*required[^>]*>/', $page) === 1, 'required again with SMTP');

    // logged emails get a stand-in sender on the site's host
    $settings = $app->settings();
    $settings['mail'] = ['transport' => 'log'];
    $settings['base_url'] = 'https://www.example.com';
    Fs::writeJson($app->varDir . '/settings.json', $settings);
    $config = "{$app->siteDir}/config.php";
    file_put_contents($config, str_replace("'from'      => 'web@example.com',", '', (string) file_get_contents($config)));
    $site = new App($app->root);
    check(!isset($site->config['mail']['from']), 'no sender anywhere');
    $mailFile = $app->varDir . '/mail.log';
    @unlink($mailFile);
    (new \Lou\Integrations($site, \Lou\Env::load($site)))->mailer()->send(new \Lou\Mail\Message(['info@example.com'], 'Hello', 'Body'));
    $log = (string) file_get_contents($mailFile);
    contains($log, "From: noreply@example.com\nTo: info@example.com\n");

    $sender = new \Lou\Mail\LogMailer($mailFile, 'web@example.com');
    $sender->send(new \Lou\Mail\Message(['info@example.com'], 'Again', 'Body'));
    contains((string) file_get_contents($mailFile), "From: web@example.com\n");
});

test('admin: the test email goes through the configured mailer and failures are shown', function () {
    [$admin, , $app] = admin_setup();
    $mailer = new ArrayMailer();
    $integrations = new \Lou\Integrations($app, \Lou\Env::load($app));
    $integrations->useMailer($mailer);
    $admin->useIntegrations($integrations);
    $r = $admin->handle(admin_req('POST', 'mail-test', ['to' => 'bence@pelda.hu'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 200 && count($mailer->sent) === 1 && $mailer->sent[0]->to === ['bence@pelda.hu'], $r->body);
    contains($mailer->sent[0]->subject, 'Lou test email');
    contains($r->body, 'alert-ok');

    $mailer->fail = true;
    $r = $admin->handle(admin_req('POST', 'mail-test', ['to' => 'bence@pelda.hu'], ['headers' => ['accept' => 'text/html']]));
    contains($r->body, 'The test email failed.');
    contains($r->body, 'SMTP down');
    check($admin->handle(admin_req('POST', 'mail-test', ['to' => 'not-an-address']))->status === 422, 'bad address');
});

test('admin: contributors may delete pages of admin.repeatable templates; copies and deletions go through the draft', function () {
    [$admin, , $app] = admin_setup('editor');
    $site = $app->siteDir;
    file_put_contents("$site/config.php", str_replace('return [', "return [\n    'admin' => ['repeatable' => ['job']],", (string) file_get_contents("$site/config.php")));
    copy("$site/templates/page.php", "$site/templates/job.php");
    foreach (['hu' => 'allas', 'en' => 'job'] as $lang => $slug) {
        Fs::writeJson("$site/content/pages/job-a/$lang.json", ['slug' => $slug, 'parent' => 'about', 'title' => "Állás $lang", 'menu_label' => 'Gépkezelő',
            'template' => 'job', 'fields' => ['hero' => ['title' => 'Gépkezelő']]]);
    }
    (new \Lou\Admin\Users($app->varDir . '/users.json'))->add('helper', 'helper-password-1', 'contributor');
    $helper = new \Lou\Admin\AdminApp(new App($app->root), new \Lou\Db\Database($app->databaseFile()), new ArraySession(['user' => 'helper', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('helper'), 'role' => 'contributor', 'started' => time(), 'seen' => time(), 'csrf' => 'tok']));
    [$admin, , $app] = [new \Lou\Admin\AdminApp(new App($app->root), new \Lou\Db\Database($app->databaseFile()), new ArraySession(['user' => 'kliens', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'), 'role' => 'editor', 'started' => time(), 'seen' => time(), 'csrf' => 'tok'])), null, new App($app->root)];

    $pages = $helper->handle(admin_req('GET', 'pages', [], ['headers' => ['accept' => 'text/html']]))->body;
    check(substr_count($pages, 'r=page-delete') === 1 && str_contains($pages, 'r=page-delete&amp;page=job-a'), 'contributors: Delete only on the repeatable page');
    check(substr_count($pages, 'r=page-duplicate') > 1, 'any page can be copied');
    $r = $helper->handle(admin_req('POST', 'page-delete', ['page' => 'about']));
    check($r->status === 422, 'contributors cannot delete other pages: ' . $r->body);

    $r = $admin->handle(admin_req('POST', 'page-duplicate', ['page' => 'job-a'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303 && str_contains($r->headers['Location'] ?? '', 'page=job-a-2'), 'redirects to the copy: ' . json_encode($r->headers));
    $copy = Fs::readJson(draft_site($app, 'kliens') . '/content/pages/job-a-2/hu.json');
    check($copy['slug'] === 'allas-2' && $copy['title'] === 'Állás hu (2)' && $copy['parent'] === 'about' && $copy['template'] === 'job' && $copy['visibility'] === 'hidden', json_encode($copy, JSON_UNESCAPED_UNICODE));
    check(!is_dir("$site/content/pages/job-a-2"), 'site/ untouched until publish');

    foreach (['about', 'home', 'nope', 'contact'] as $bad) { // about has a page under it, the home template links to contact
        $r = $admin->handle(admin_req('POST', 'page-delete', ['page' => $bad]));
        check($r->status === 422, "$bad must not be deletable: {$r->body}");
    }
    $r = $admin->handle(admin_req('POST', 'page-delete', ['page' => 'job-a'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303 && !is_dir(draft_site($app, 'kliens') . '/content/pages/job-a'), 'deleted in the draft');

    // goes live through the normal review + publish (an admin publishes)
    $admin->handle(admin_req('POST', 'submit', ['summary' => 'jobs']));
    [$boss] = [new \Lou\Admin\AdminApp($app, new \Lou\Db\Database($app->databaseFile()), new ArraySession(['user' => 'bence', 'sv' => (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('bence'), 'role' => 'admin', 'started' => time(), 'seen' => time(), 'csrf' => 'tok']))];
    $rev = (string) \Lou\Content\Workspace::staging($app)->meta()['rev'];
    $boss->handle(admin_req('POST', 'publish', ['rev' => $rev], ['headers' => ['accept' => 'text/html']]));
    check(is_dir("$site/content/pages/job-a-2") && !is_dir("$site/content/pages/job-a"), 'published: copy added, original deleted');
    check(Fs::readJson("$site/content/pages/job-a-2/hu.json")['visibility'] === 'hidden', 'the copy waits hidden until someone shows it');
});

test('admin: actions that redirect leave a one-time notice on the next page', function () {
    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $r = $admin->handle(admin_req('POST', 'backup', [], $html));
    check($r->status === 303, 'backup redirects');
    $page = $admin->handle(admin_req('GET', 'backups', [], $html))->body;
    contains($page, 'class="notice notice-ok" role="status">Backup created: lou-backup-');
    contains($page, '<th>Created</th>');
    check(!str_contains($admin->handle(admin_req('GET', 'backups', [], $html))->body, 'Backup created'), 'shown only once');

    $admin->handle(admin_req('POST', 'redirect', ['from' => '/regi/', 'action' => 'page', 'target' => 'contact|hu']));
    $page = $admin->handle(admin_req('GET', 'redirects', [], $html))->body;
    contains($page, 'Redirect from /regi/ saved.');
    contains($page, 'value="contact|hu" selected', 'the row shows its current target');
    contains($page, 'data-confirm="Delete the redirect from /regi/?');
    $admin->handle(admin_req('POST', 'redirect', ['from' => '/regi/', 'action' => 'delete']));
    $page = $admin->handle(admin_req('GET', 'redirects', [], $html))->body;
    contains($page, 'Redirect from /regi/ deleted.');
    contains($page, 'No redirects yet.');
});

test('admin: times are rendered as <time> in UTC for admin.js to localise', function () {
    check(AdminApp::stamp('2026-11-25T19:46:38+00:00') === '<time datetime="2026-11-25T19:46:38Z">2026-11-25 19:46 UTC</time>', AdminApp::stamp('2026-11-25T19:46:38+00:00'));
    check(AdminApp::stamp('2026-11-25 19:46:38') === '<time datetime="2026-11-25T19:46:38Z">2026-11-25 19:46 UTC</time>', 'SQLite format is UTC');
    check(AdminApp::stamp('2026-11-25T20:46:38+01:00', true) === '<time datetime="2026-11-25T19:46:38Z" data-date>2026-11-25</time>', 'offsets are converted');
    check(AdminApp::stamp(0) === '<time datetime="1970-01-01T00:00:00Z">1970-01-01 00:00 UTC</time>', 'Unix time');
    check(AdminApp::stamp('not a date <b>') === 'not a date &lt;b&gt;' && AdminApp::stamp(null) === '', 'bad input is escaped');
});

test('admin: long or rarely used sections are native <details> accordions', function () {
    [$admin] = admin_setup();
    $get = fn (string $r) => $admin->handle(admin_req('GET', $r, [], ['headers' => ['accept' => 'text/html']]))->body;
    $a = $get('assistants');
    check(substr_count($a, '<details class="fold"') === 8 && substr_count($a, '<details class="fold" open>') === 1, 'one accordion per client (chat apps open), then tokens, app credentials and technical details');
    contains($a, 'data-fold-all="#clients"');
    contains($get('theme'), '<summary>How it works</summary>');
    $edit = $get('edit');
    contains($edit, '<details class="fold fold-panel"><summary><h2>Page settings</h2>', 'page settings start collapsed');
    check(!str_contains($edit, 'fold-panel" open'), 'no editor panel section starts open');
    contains($edit, '<summary><h2>Share</h2>');
});

test('admin: undo, redo and Review sit in a bar at the top of the editor panel', function () {
    [$admin] = admin_setup();
    $edit = $admin->handle(admin_req('GET', 'edit', [], ['query' => ['page' => 'about', 'lang' => 'en'], 'headers' => ['accept' => 'text/html']]))->body;
    $bar = strpos($edit, '<div class="draft-bar">');
    check($bar !== false && $bar < strpos($edit, 'Page settings'), 'draft bar comes before page settings');
    foreach (['id="undo"', 'id="redo"', '?r=review"', 'id="status"'] as $needle) {
        $at = strpos($edit, $needle);
        check($at > $bar && $at < strpos($edit, 'Page settings'), "$needle is in the draft bar");
    }
    contains($edit, 'aria-label="Undo" title="Undo">↶</button>', 'undo is an icon button with an accessible name');
    contains($edit, 'aria-label="Redo" title="Redo">↷</button>');
    contains($edit, 'title="Review and submit">Review</a>', 'short Review label, full text on hover');
});

test('admin: backups can be deleted (admins only, only real backup files)', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $admin->handle(admin_req('POST', 'backup', [], $html));
    $file = basename(glob($app->varDir . '/backups/*.zip')[0]);
    $page = $admin->handle(admin_req('GET', 'backups', [], $html))->body;
    contains($page, 'data-confirm="Delete the backup ' . $file . ' permanently?');
    check($admin->handle(admin_req('POST', 'backup-delete', ['file' => '../users.json']))->status === 422, 'no path tricks');
    check($admin->handle(admin_req('POST', 'backup-delete', ['file' => 'nope.zip']))->status === 422, 'unknown file');
    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('POST', 'backup-delete', ['file' => $file], $html))->status === 403, 'editors cannot delete');
    check($admin->handle(admin_req('POST', 'backup-delete', ['file' => $file], $html))->status === 303, 'deleted');
    check(!is_file($app->varDir . "/backups/$file") && is_file($app->varDir . '/users.json'), 'only the backup is gone');
    contains($admin->handle(admin_req('GET', 'backups', [], $html))->body, "Backup $file deleted.");
});

test('backup clean up: lists what a rule matches, deletes only the ticked ones', function () {
    [$admin, $session, $app, $db] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $dir = $app->varDir . '/backups';
    $src = (new Backup($app))->create();
    foreach (['20261101-100000', '20261110-100000', '20261120-100000', '20261201-100000'] as $at) {
        copy($src, "$dir/lou-backup-site-$at.zip");
    }
    copy($src, "$dir/before-restore-20261105-090000.zip");
    unlink($src);
    touch("$dir/note.txt");
    $backup = new Backup($app);
    check(array_column($backup->all(), 'file') === ['lou-backup-site-20261201-100000.zip', 'lou-backup-site-20261120-100000.zip',
        'lou-backup-site-20261110-100000.zip', 'before-restore-20261105-090000.zip', 'lou-backup-site-20261101-100000.zip'], 'newest first, every kind');
    $names = fn (array $l) => array_column($l, 'file');
    check($names($backup->cleanupCandidates(gmmktime(10, 0, 0, 11, 10, 2026), null)) === ['before-restore-20261105-090000.zip', 'lou-backup-site-20261101-100000.zip'], 'strictly before');
    check($names($backup->cleanupCandidates(null, 3)) === ['before-restore-20261105-090000.zip', 'lou-backup-site-20261101-100000.zip'], 'keep the newest 3');
    check(count($backup->cleanupCandidates(null, 9)) === 0, 'keeping more than there are deletes nothing');
    check($names($backup->cleanupCandidates(gmmktime(0, 0, 0, 11, 6, 2026), 4)) === ['lou-backup-site-20261101-100000.zip'], 'both rules must match');
    foreach ([[null, null], [null, 0]] as [$b, $k]) {
        try {
            $backup->cleanupCandidates($b, $k);
            check(false, 'refused');
        } catch (LouException) {
        }
    }

    $page = $admin->handle(admin_req('GET', 'backups', [], $html))->body;
    contains($page, '<li><a href="/_lou/admin.php?r=backup-cleanup"><span>Clean up backups</span></a></li>'); // in the submenu, not the page header
    $page = $admin->handle(admin_req('GET', 'backup-cleanup', [], $html))->body;
    contains($page, '<li><a href="/_lou/admin.php?r=backup-cleanup" aria-current="page"><span>Clean up backups</span></a></li>');
    contains($page, '5 backups, ');
    check(!str_contains($page, 'name="file[]"'), 'no list before a rule is chosen');

    // no time zone under Profile: the browser's, sent along as UTC by admin.js
    $page = $admin->handle(admin_req('GET', 'backup-cleanup', [], $html + ['query' => ['mode' => 'before', 'before' => '2026-11-10T11:00', 'before_utc' => '2026-11-10T10:00:00.000Z']]))->body;
    contains($page, '2 backups would be deleted');
    contains($page, 'name="file[]" value="before-restore-20261105-090000.zip" checked');
    contains($page, 'value="2026-11-10T11:00"', 'the rule is kept in the form');
    contains($page, '3 backups stay.');
    // a picked time zone wins: 11:00 in Budapest is 10:00 UTC, so the 10:00 UTC backup is not before it
    (new Users($app->varDir . '/users.json'))->setPrefs('bence', Lou\Admin\Prefs::fromArray(['timezone' => 'Europe/Budapest']));
    $tz = new AdminApp($app, $db, $session);
    $page = $tz->handle(admin_req('GET', 'backup-cleanup', [], $html + ['query' => ['mode' => 'before', 'before' => '2026-11-10T11:00', 'before_utc' => '2026-11-01T00:00:00.000Z']]))->body;
    contains($page, '2 backups would be deleted');
    contains($page, 'In your time zone (Europe/Budapest).');
    $page = $admin->handle(admin_req('GET', 'backup-cleanup', [], $html + ['query' => ['mode' => 'keep', 'keep' => '1']]))->body;
    contains($page, '4 backups would be deleted');
    contains($admin->handle(admin_req('GET', 'backup-cleanup', [], $html + ['query' => ['mode' => 'keep', 'keep' => '0']]))->body, 'Enter how many backups to keep (1 or more).');
    contains($admin->handle(admin_req('GET', 'backup-cleanup', [], $html + ['query' => ['mode' => 'before', 'before' => 'soon']]))->body, 'Pick a date and time.');
    contains($admin->handle(admin_req('GET', 'backup-cleanup', [], $html + ['query' => ['mode' => 'keep', 'keep' => '10']]))->body, 'No backup matches. Nothing would be deleted.');
    check(count(glob("$dir/*.zip")) === 5, 'looking deletes nothing');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'backup-cleanup', [], $html))->status === 403, 'admins only');
    check($admin->handle(admin_req('POST', 'backup-cleanup', ['file' => []]))->status === 422, 'nothing ticked');
    $r = $admin->handle(admin_req('POST', 'backup-cleanup', ['file' => ['lou-backup-site-20261101-100000.zip', '../users.json', 'gone.zip', 'note.txt']], $html));
    check($r->status === 303, 'deleted');
    check(!is_file("$dir/lou-backup-site-20261101-100000.zip") && is_file("$dir/before-restore-20261105-090000.zip"), 'only the ticked one, the unticked stays');
    check(is_file($app->varDir . '/users.json') && is_file("$dir/note.txt"), 'no path tricks, only .zip files');
    contains($admin->handle(admin_req('GET', 'backups', [], $html))->body, 'Deleted 1 backup.');
    contains((string) $db->run("SELECT detail FROM audit_log WHERE action = 'backup-cleanup'")->fetchColumn(), 'lou-backup-site-20261101-100000.zip');
});

test('admin: a restored backup goes to Review, and unsafe backups are refused', function () {
    [$admin, , $app] = admin_setup();
    $home = "{$app->siteDir}/content/pages/home/en.json";
    $backup = (new Backup($app))->create();
    editJson($home, fn ($d) => ['title' => 'Changed after the backup'] + $d);
    $before = file_get_contents($home);

    $r = $admin->handle(admin_req('POST', 'restore', ['parts_chosen' => '1', 'parts' => ['content', 'media', 'design']], [], ['backup' => ['tmp_name' => $backup, 'name' => 'b.zip', 'error' => UPLOAD_ERR_OK]]));
    check($r->status === 303 && str_contains($r->headers['Location'], 'r=review'), 'goes to Review: ' . $r->status);
    check(file_get_contents($home) === $before, 'site/ is untouched until publish');
    $staging = \Lou\Content\Workspace::staging($app);
    check($staging->changedFiles() === ['content/pages/home/en.json'], json_encode($staging->changedFiles()));
    check(str_starts_with($staging->meta()['submissions'][0]['summary'], 'Restore from b.zip'), 'summary');

    $again = $admin->handle(admin_req('POST', 'restore', [], ['headers' => ['accept' => 'text/html']], ['backup' => ['tmp_name' => $backup, 'name' => 'b.zip', 'error' => UPLOAD_ERR_OK]]));
    contains($again->body, 'waiting on Review', 'refused while staging is open');
    $admin->handle(admin_req('POST', 'reject'));

    // a backup made elsewhere, with code in a template and an .htaccess in assets
    foreach (['templates/page.php' => "<?php ('sys' . 'tem')('id') ?>", 'assets/.htaccess' => "Require all granted\n", 'assets/x.php' => '<?php echo 1;',
        'assets/x.PHP' => '<?php echo 1;', 'assets/x.phtml' => '<?php echo 1;', 'assets/x.phar' => 'x', 'assets/x.php.jpg' => 'x', 'templates/Page.Php' => 'x'] as $rel => $code) {
        $root2 = install();
        $other = new App($root2);
        Fs::write("$root2/site/$rel", $code);
        $evil = (new Backup($other))->create();
        $r = $admin->handle(admin_req('POST', 'restore', [], ['headers' => ['accept' => 'text/html']], ['backup' => ['tmp_name' => $evil, 'name' => 'evil.zip', 'error' => UPLOAD_ERR_OK]]));
        contains($r->body, 'was not restored', "$rel refused");
        check(!$staging->exists(), "$rel: nothing on staging");
    }
    check(file_get_contents($home) === $before, 'site/ still untouched');
});

test('admin: admins choose what a backup includes and what a restore puts back', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $site = $app->siteDir;
    Fs::write("$site/assets/uploads/2026/kep.jpg", 'jpg');
    Fs::write("{$app->varDir}/history/20261130-120000-000000/meta.json", '{}');

    // the list links to two subpages, which show as sub-items under Backups in the sidebar
    $page = $admin->handle(admin_req('GET', 'backups', [], $html))->body;
    contains($page, '<a class="btn btn-primary" href="/_lou/admin.php?r=backup-new">Create backup</a>');
    check(!str_contains($page, '<a class="btn" href="/_lou/admin.php?r=backup-restore">'), 'the header keeps one main action; the submenu has Restore');
    contains($page, '<li><a href="/_lou/admin.php?r=backup-restore"><span>Restore a backup</span></a></li>');
    contains($page, '<li class="has-sub open"><a href="/_lou/admin.php?r=backups">');
    contains($page, '<li><a href="/_lou/admin.php?r=backups" aria-current="page"><span>All backups</span></a></li>');
    contains($page, '<li><a href="/_lou/admin.php?r=backup-new"><span>Create backup</span></a></li>');

    $page = $admin->handle(admin_req('GET', 'backup-new', [], $html))->body;
    contains($page, '<li><a href="/_lou/admin.php?r=backup-new" aria-current="page"><span>Create backup</span></a></li>');
    contains($page, '<legend>What to include</legend>');
    contains($page, 'name="parts[]" value="content" checked>');
    contains($page, 'name="parts[]" value="media" checked>');
    contains($page, 'name="parts[]" value="history">', 'edit history is left out unless ticked');
    check(!str_contains($page, 'value="themes"'), 'no stored themes here, so no option for them');
    check(strpos($page, 'value="history"') < strpos($page, '>Start backup now</button>'), 'the button comes after the choices');
    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'backup-new', [], $html))->status === 403, 'admins only');

    $page = $admin->handle(admin_req('GET', 'backup-restore', [], $html))->body;
    contains($page, '<li><a href="/_lou/admin.php?r=backup-restore" aria-current="page"><span>Restore a backup</span></a></li>');
    contains($page, '<legend>What to restore</legend>');
    contains($page, 'name="parts[]" value="database" checked>');

    // the old form (no choice) and the default choice make the same backup
    $admin->handle(admin_req('POST', 'backup', [], $html));
    sleep(1); // backup names have one-second resolution
    $r = $admin->handle(admin_req('POST', 'backup', ['parts_chosen' => '1', 'parts' => ['content', 'evil']], $html));
    check($r->status === 303, 'unknown parts are ignored');
    $files = glob($app->varDir . '/backups/*.zip');
    check(count($files) === 2, 'two backups');
    $parts = array_map(fn ($f) => Backup::manifest($f)['parts'], $files);
    sort($parts);
    check($parts === [['content'], ['content', 'media', 'design', 'database']], json_encode($parts));
    $page = $admin->handle(admin_req('GET', 'backups', [], $html))->body;
    contains($page, '<th>Contains</th>');
    contains($page, '<td>Everything</td>');
    contains($page, '<span class="badge badge-muted">Partial</span> Pages and texts</td>');

    $r = $admin->handle(admin_req('POST', 'backup', ['parts_chosen' => '1'], $html));
    contains($r->body, 'Choose at least one thing to include.', 'nothing ticked');

    // restoring only the database puts nothing on Review
    $full = (new Backup($app))->create(null, null, null, ['content', 'media', 'design', 'database', 'history']);
    (new \Lou\Db\Database($app->databaseFile()))->audit('admin', 'after-backup', 'x', 'bence');
    editJson("$site/content/pages/home/en.json", fn ($d) => ['title' => 'Changed after the backup'] + $d);
    file_put_contents("$site/assets/css/site.css", "/* changed */\n", FILE_APPEND);
    $upload = fn (array $post) => $admin->handle(admin_req('POST', 'restore', ['parts_chosen' => '1'] + $post, $html, ['backup' => ['tmp_name' => $full, 'name' => 'b.zip', 'error' => UPLOAD_ERR_OK]]));
    $r = $upload(['parts' => ['database']]);
    check($r->status === 303 && str_contains($r->headers['Location'], 'r=backups'), 'back to Backups');
    contains($admin->handle(admin_req('GET', 'backups', [], $html))->body, 'Restored: Form submissions and subscribers. The site itself was not changed.');
    $staging = \Lou\Content\Workspace::staging($app);
    check(!$staging->exists(), 'nothing on Review');
    $pdo = new PDO('sqlite:' . $app->databaseFile());
    check((int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'after-backup'")->fetchColumn() === 0, 'database restored');

    // restoring only the pages leaves the design as it is now
    $r = $upload(['parts' => ['content']]);
    check(str_contains($r->headers['Location'] ?? '', 'r=review'), 'pages go to Review');
    check($staging->changedFiles() === ['content/pages/home/en.json'], json_encode($staging->changedFiles()));
    $admin->handle(admin_req('POST', 'reject'));

    // edit history in a backup gets the template checks too
    Fs::write("{$app->varDir}/history/20261130-130000-000000/before/templates/page.php", "<?php ('sys' . 'tem')('id') ?>");
    $evil = (new Backup($app))->create(null, null, null, ['history']);
    $r = $admin->handle(admin_req('POST', 'restore', ['parts_chosen' => '1', 'parts' => ['history']], $html, ['backup' => ['tmp_name' => $evil, 'name' => 'e.zip', 'error' => UPLOAD_ERR_OK]]));
    contains($r->body, 'was not restored');
    contains($r->body, 'history/20261130-130000-000000/before/templates/page.php');
});

test('backup: restoring a database removes the assistant sign-ins it carried', function () {
    $app = new App(install());
    $db = new Database($app->databaseFile());
    $db->run("INSERT INTO oauth_grants (id, client_id, user, name, sv, created_at) VALUES ('g1', 'c1', 'bence', 'Claude', 0, '2026-12-01')");
    $db->run("INSERT INTO oauth_tokens (hash, grant_id, kind, expires) VALUES ('h1', 'g1', 'access', 9999999999)");
    $file = (new Backup($app))->create(null, null, null, ['content', 'design', 'database']);
    unset($db);
    (new Backup($app))->restore($file, null, null);
    $db = new Database($app->databaseFile());
    check((int) $db->run('SELECT COUNT(*) FROM oauth_grants')->fetchColumn() === 0, 'grants are gone');
    check((int) $db->run('SELECT COUNT(*) FROM oauth_tokens')->fetchColumn() === 0, 'tokens are gone');
});

test('admin: site details edit the shared texts of every page in the draft, then go live with a publish', function () {
    [$admin, , $app] = admin_setup('editor');
    $page = $admin->handle(admin_req('GET', 'site-details', [], ['headers' => ['accept' => 'text/html'], 'query' => ['lang' => 'en']]));
    check($page->status === 200, 'editors can open site details');
    contains($page->body, 'These texts appear on every page.');
    contains($page->body, 'name="details[company]" value="Example Ltd."');
    contains($page->body, 'name="strings[form.send]"', 'labels and buttons are editable too');
    $r = $admin->handle(admin_req('POST', 'site-details', ['lang' => 'en', 'details' => ['company' => 'New <b>Name</b> Ltd.', 'email' => 'info@example.com'], 'strings' => ['form.send' => 'Send it']], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303 && str_contains($r->headers['Location'], 'r=site-details&lang=en'), 'back to the form');
    $draft = \Lou\Support\Fs::readJson(draft_site($app, 'kliens') . '/content/site/en.json');
    check($draft['company'] === 'New Name Ltd.', 'plain text, tags stripped');
    check(\Lou\Support\Fs::readJson(draft_site($app, 'kliens') . '/content/strings/en.json')['form.send'] === 'Send it', 'strings saved');
    check(\Lou\Support\Fs::readJson($app->siteDir . '/content/site/en.json')['company'] === 'Example Ltd.', 'the live site is untouched until published');
    check(\Lou\Support\Fs::readJson(draft_site($app, 'kliens') . '/content/site/hu.json') === \Lou\Support\Fs::readJson($app->siteDir . '/content/site/hu.json'), 'other languages stay as they were');
    $r = $admin->handle(admin_req('POST', 'site-details', ['lang' => 'en', 'details' => ['new_key' => 'x']]));
    check($r->status >= 400, 'only existing texts can change');
    submit_and_publish($admin, $app, 'Company name');
    $pages = array_merge(glob($app->root . '/public/en/index.html') ?: [], glob($app->root . '/public/en/*/index.html') ?: []);
    check(count($pages) > 1, 'several English pages');
    foreach ($pages as $html) {
        $footer = strstr((string) file_get_contents($html), '<footer') ?: '';
        check(str_contains($footer, 'New Name Ltd.') && !str_contains($footer, 'Example Ltd.'), "every page's footer shows the new name: $html");
    }
});

test('admin css: the full-width buttons on the login screens (log in, two-step code, forgot password, set password) are centred and a little taller', function () {
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    check(preg_match('/\.login>\.btn\{([^}]*)\}/', $css, $m) === 1, 'a rule for buttons directly in a login card');
    contains($m[1], 'justify-content:center');
    contains($m[1], 'padding-block:.6rem');
    foreach (['login', 'login-code', 'forgot', 'welcome'] as $view) {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . "/src/Admin/views/$view.php");
        check(preg_match('~class="card login"[^>]*>(?:(?!</form>).)*?\n\s*<button class="btn btn-primary"~s', $src) === 1, "$view: the button sits directly in the login card");
    }
});
