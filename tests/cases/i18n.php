<?php

declare(strict_types=1);

use Lou\Admin\I18n;
use Lou\Admin\Prefs;
use Lou\Admin\Users;
use Lou\App;
use Lou\Support\Fs;

/** Every English text the admin translates: [text => file it is used in]. */
function i18n_keys(): array
{
    $src = dirname(__DIR__, 2) . '/src/Admin';
    $keys = [];
    foreach ([...glob("$src/views/*.php"), "$src/AdminApp.php", ...glob("$src/Routes/*.php")] as $f) {
        preg_match_all('/(?:\$t(?:->plain)?|->tr)\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/', (string) file_get_contents($f), $m);
        foreach ($m[1] as $lit) {
            $keys[stripcslashes(substr($lit, 1, -1))] = basename($f);
        }
    }
    // the official plugins' admin pages (their texts are in Lou's translation files) and their side menu items
    $plugins = dirname(__DIR__, 2) . '/plugins';
    foreach ([...glob("$plugins/*/views/*.php"), ...glob("$plugins/*/src/*.php")] as $f) {
        preg_match_all('/(?:\$t(?:->plain)?|->tr)\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")/', (string) file_get_contents($f), $m);
        foreach ($m[1] as $lit) {
            $keys[stripcslashes(substr($lit, 1, -1))] = basename($f);
        }
    }
    foreach (glob("$plugins/*/Plugin.php") as $f) {
        preg_match_all('/->menuItem\(\s*\'[^\']*\',\s*\'([^\']*)\'(?:[^;]*?\'(\{[^\']*)\'\))?/s', (string) file_get_contents($f), $m);
        foreach ([...$m[1], ...array_filter($m[2])] as $text) {
            $keys[$text] = 'Plugin.php';
        }
    }
    foreach (i18n_js_keys() as $text => $js) {
        $keys[$text] = $js;
    }
    // the Review screen's change descriptions
    preg_match_all('/say\(\$tr, \'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Content/ChangeList.php'), $m);
    foreach ($m[1] as $lit) {
        $keys[stripcslashes($lit)] = 'ChangeList.php';
    }
    // the redirect import's row messages, and why an uploaded spreadsheet could not be read
    preg_match_all('/say\(\$(?:this->)?tr, \'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Content/RedirectTable.php'), $m);
    foreach ($m[1] as $lit) {
        $keys[stripcslashes($lit)] = 'RedirectTable.php';
    }
    preg_match_all('/new LouException\(\'([^\']*)\'\)/', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Support/Xlsx.php'), $m);
    foreach ($m[1] as $lit) {
        $keys[$lit] = 'Xlsx.php';
    }
    $consts = (new ReflectionClass(Lou\Content\ChangeList::class))->getConstants();
    foreach ([...array_values($consts['GROUPS']), ...array_values($consts['LANGUAGES']), ...array_values($consts['PAGE_KEYS']), 'yes', 'no'] as $text) {
        $keys[$text] = 'ChangeList.php';
    }
    // Users' own messages reach the admin as exceptions, translated where they are shown
    preg_match_all('/new LouException\(\'([^\'.]*\.?)\'\)/', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/Users.php'), $m);
    foreach ($m[1] as $lit) {
        $keys[$lit] = 'Users.php';
    }
    $keys['Passwords must be at least 10 characters'] = 'Users.php';
    // the Security page's admin address checks (AdminAccess, CloudflareAccess) reach the admin as exceptions too
    // and so do the Media library's and the uploaders' (MediaLibrary, FileUpload, ImageProcessor)
    foreach (['src/Admin/AdminAccess.php', 'src/Http/CloudflareAccess.php', 'src/Admin/MediaLibrary.php', 'src/Admin/FileUpload.php', 'src/Admin/ImageProcessor.php'] as $f) {
        preg_match_all('/new LouException\(\'([^\']*)\'\)/', (string) file_get_contents(dirname(__DIR__, 2) . '/' . $f), $m);
        foreach ($m[1] as $lit) {
            $keys[$lit] = basename($f);
        }
    }
    // and so do the messages of the settings, backups, updates, themes, Review and the editor's saves (AdminApp::trError)
    foreach ([...array_map(fn (string $f): string => 'src/Admin/Routes/' . basename($f), glob(dirname(__DIR__, 2) . '/src/Admin/Routes/*.php') ?: []),
        'src/App.php', 'src/Admin/AdminApp.php', 'src/Admin/EntryForm.php', 'src/Content/ContentStore.php', 'src/Content/PageMaker.php', 'src/Content/History.php',
        'src/Content/Workspace.php', 'src/Bridge/Tokens.php', 'src/Bridge/SiteUpdates.php', 'src/Bridge/OAuth.php', 'src/Bridge/PathPolicy.php',
        'src/Support/QrCode.php', 'src/Backup/Backup.php', 'src/Setup/Release.php', 'src/Setup/SiteArchive.php', 'src/Setup/ThemeLibrary.php',
        'src/Setup/Updater.php', 'src/Mail/MailSettings.php', 'src/Mail/PhpMailerMailer.php', 'plugins/newsletter/src/MailchimpProvider.php', 'plugins/newsletter/src/Subscribe.php',
        'src/Integrations.php', 'src/Build/Maintenance.php', 'src/Build/Redirects.php', 'src/Build/Job.php'] as $f) {
        preg_match_all('/new LouException\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*[,)]/', (string) file_get_contents(dirname(__DIR__, 2) . '/' . $f), $m);
        foreach ($m[1] as $lit) {
            $keys[stripcslashes($lit)] = basename($f);
        }
    }
    // the Site health page's sentences and hints (ProblemLog::SAY, ::HINT), and the report email (Reporter)
    foreach ([...array_values(Lou\Problems\ProblemLog::SAY), ...array_values(Lou\Problems\ProblemLog::HINT)] as $text) {
        $keys[$text] = 'ProblemLog.php';
    }
    preg_match_all('/\$t->plain\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Problems/Reporter.php'), $m);
    foreach ($m[1] as $lit) {
        $keys[stripcslashes($lit)] = 'Reporter.php';
    }
    // values shown through $t($value): submission and subscriber states, kinds of change
    foreach (['ok', 'partial', 'failed', 'synced', 'added', 'modified', 'changed', 'deleted'] as $text) {
        $keys[$text] = 'dynamic';
    }
    // the editor's undo/redo labels (AdminApp::historyState) and the item toolbar's errors (ContentStore::itemAction)
    foreach (['Text edit', 'Image change', 'Image description', 'Page settings', 'Text on every page', 'Image on every page', 'Duplicate', 'Delete', 'Move', 'Change',
        'Nothing to undo on this page', 'Nothing to redo on this page', 'This is already the first item', 'This is already the last item',
        'The last item of a list can\'t be deleted. Ask your assistant to remove the whole section.',
        'This backup holds none of the parts you chose to restore.', 'There is nothing to back up in the parts you chose.',
        // why a page can't be deleted (PageMaker::blocker) and the built-in page type (PageMaker::types)
        'The home page and the not-found page can\'t be deleted.', 'It has pages under it. Delete or move those first.',
        'It lists a collection, so it can\'t be deleted here. You can hide it instead.',
        'The site\'s design links to it directly, so a developer has to change that first. You can hide it instead.',
        'Blank page', 'A page with a heading and text, for you to fill in.',
        // why a captcha secret key was refused (TurnstileCaptcha / RecaptchaCaptcha::checkSecret)
        'The secret key is not valid', 'The service could not be reached. Try again later.'] as $text) {
        $keys[$text] = 'dynamic';
    }
    // why custom CSS is refused (CustomCss::check) and what it should check (CustomCss::warnings), on the Custom CSS page
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Build/CustomCss.php');
    preg_match_all('/(?:say\(\$tr, |return \[)\'((?:[^\'\\\\]|\\\\.)*)\'/', $css, $m);
    foreach ($m[1] as $lit) {
        $keys[stripcslashes($lit)] = 'CustomCss.php';
    }
    // what the security policy blocks in custom code (CustomCode::blocked, shown on the Custom code page)
    foreach (Lou\Build\CustomCode::BLOCKED as $text) {
        $keys[$text] = 'dynamic';
    }
    return $keys;
}

/** The admin's scripts that translate with t('…'): admin.js, the ones only some pages load (Lou\Admin\Scripts) and editor.js. */
function i18n_scripts(): array
{
    return ['admin.js', ...array_keys(Lou\Admin\Scripts::OPTIONAL), 'editor.js'];
}

/** The texts the admin's scripts translate with t('…'): [text => file]. */
function i18n_js_keys(): array
{
    $keys = [];
    foreach (i18n_scripts() as $js) {
        preg_match_all('/\bt\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', (string) file_get_contents(dirname(__DIR__, 2) . "/stubs/_lou/$js"), $m);
        foreach ($m[1] as $lit) {
            $keys[stripcslashes($lit)] ??= $js;
        }
    }
    return $keys;
}

/** Placeholders and tags of a message, to compare a translation with its English key. */
function i18n_shape(string $s): array
{
    preg_match_all('/\{!?[a-z_]+\}|<\/?[a-z]+>/', $s, $m);
    sort($m[0]);
    return array_values(array_unique($m[0]));
}

test('i18n: every admin text has a Hungarian translation with the same placeholders and tags', function () {
    $hu = require dirname(__DIR__, 2) . '/src/Admin/lang/hu.php';
    $keys = i18n_keys();
    check(count($keys) > 300, 'the extractor found only ' . count($keys) . ' texts');
    $unused = array_diff_key($hu, $keys);
    check(!$unused, "translations nothing uses any more (remove them):\n  " . implode("\n  ", array_keys($unused)));
    $missing = array_diff_key($keys, $hu);
    check(!$missing, "missing Hungarian translations:\n  " . implode("\n  ", array_map(fn ($k, $f) => "$f: $k", array_keys($missing), $missing)));
    foreach ($hu as $en => $text) {
        check(i18n_shape($en) === i18n_shape($text), "placeholders or tags differ: '$en' → '$text'");
        check(!str_contains($en . $text, '"'), "no straight double quotes (they would end an HTML attribute): $en");
        check(substr_count($en, '|') === 0 || str_contains($en, '{n}'), "a one|many text needs {n}: $en");
        check(trim($text) !== '', "empty translation: $en");
    }
});

test('i18n: admin.js and editor.js get exactly the strings they use', function () {
    $js = array_keys(i18n_js_keys());
    sort($js);
    $list = I18n::JS;
    sort($list);
    check($js === $list, 'I18n::JS and the scripts disagree: ' . implode(', ', array_merge(array_diff($js, $list), array_diff($list, $js))));
    check(I18n::load('en')->js() === [], 'English needs no strings');
    check(count(I18n::load('hu')->js()) === count(I18n::JS), 'Hungarian has them all');
});

test('i18n: the admin scripts show no English text without t()', function () {
    foreach (i18n_scripts() as $js) {
        $code = (string) file_get_contents(dirname(__DIR__, 2) . "/stubs/_lou/$js");
        // a sentence-like literal outside t('…'), or a literal label, tip or hint in the editor's own toolbars
        preg_match_all('/(?<!\bt\()\'[^\'A-Za-z]{0,3}[A-Z][a-z]+(?: [a-z]+)+[^\']*\'|\b(?:button|hint)\(\s*\'[^\']*[A-Za-z][^\']*\'|\bel\(\'[^\']*\', \'[^\']*\', \'[^\']*[A-Za-z][^\']*\'|\.title = \'[^\']*[A-Za-z]/', $code, $m);
        check(!$m[0], "$js has English text that is not translated (wrap it in t('…') and add it to I18n::JS):\n  " . implode("\n  ", $m[0]));
    }
});

test('i18n: visitor-facing fallback texts have every key and placeholder in every language', function () {
    $sets = [
        'Forms\\Strings' => Lou\Plugin\Forms\Strings::DEFAULTS,
        'ErrorPages' => Lou\Build\ErrorPages::DEFAULTS,
        'Maintenance' => Lou\Build\Maintenance::DEFAULTS,
        'SearchIndex' => Lou\Build\SearchIndex::STRINGS,
    ];
    foreach ($sets as $name => $set) {
        check(isset($set['en'], $set['hu'], $set['de']), "$name has English, Hungarian and German");
        $flat = static fn (array $a): array => iterator_to_array(new RecursiveIteratorIterator(new RecursiveArrayIterator($a)), false);
        foreach ($set as $lang => $texts) {
            check(array_keys($texts) === array_keys($set['en']), "$name: $lang has the same keys as en");
            foreach (array_keys($set['en']) as $k) {
                $en = implode(' ', (array) $set['en'][$k]);
                $tr = implode(' ', (array) $texts[$k]);
                check(i18n_shape($en) === i18n_shape($tr), "$name: $lang.$k keeps the placeholders");
                check(trim($tr) !== '', "$name: $lang.$k is empty");
            }
        }
    }
});

test('i18n: form messages fall back to Lou\'s Hungarian, and the site\'s own strings win', function () {
    $root = install();
    $app = new App($root);
    Fs::write($app->siteDir . '/content/strings/hu.json', '{}'); // a site without form texts of its own
    $hu = new Lou\Plugin\Forms\Strings($app, 'hu');
    check($hu->get('form.back') === 'Vissza', $hu->get('form.back'));
    check($hu->get('form.error.required', ['field' => 'Név']) === 'A(z) Név mező kitöltése kötelező.', $hu->get('form.error.required', ['field' => 'Név']));
    check((new Lou\Plugin\Forms\Strings($app, 'fr'))->get('form.back') === 'Back', 'other languages get English');
    Fs::write($app->siteDir . '/content/strings/hu.json', (string) json_encode(['form.back' => 'Vissza az űrlaphoz']));
    check((new Lou\Plugin\Forms\Strings($app, 'hu'))->get('form.back') === 'Vissza az űrlaphoz', 'the site\'s strings win');
    check((new Lou\Plugin\Forms\Strings($app, 'hu'))->get('form.error') === 'Kérjük, ellenőrizze a megjelölt mezőket.', 'and the rest still falls back');
});

test('i18n: translating escapes values, picks plural forms and falls back to English', function () {
    $hu = I18n::load('hu');
    check($hu('Log out') === 'Kijelentkezés', $hu('Log out'));
    check($hu('Not a known text') === 'Not a known text', 'unknown texts stay English');
    check($hu('Copy {what}', ['what' => '<b>']) === 'Másolás: &lt;b&gt;', 'values are escaped');
    check($hu->plain('Copy {what}', ['what' => '<b>']) === 'Másolás: <b>', 'plain() leaves escaping to the caller');
    check($hu('Published {!time}', ['time' => '<time>x</time>']) === 'Közzétéve: <time>x</time>', '{!name} is inserted as HTML');
    $en = I18n::load('en');
    check($en('{n} file|{n} files', ['n' => 1]) === '1 file' && $en('{n} file|{n} files', ['n' => 3]) === '3 files', 'English plurals');
    check($hu('{n} file|{n} files', ['n' => 3]) === '3 fájl', 'Hungarian has one form');
    check(I18n::load('xx')->lang === 'en', 'unknown languages fall back to English');
    check(I18n::negotiate('de-DE,de;q=0.9,hu;q=0.8,en;q=0.5') === 'hu', 'best supported language');
    check(I18n::negotiate('en-GB,en;q=0.9') === 'en' && I18n::negotiate('fr') === null, 'English, or none');
});

test('i18n: dates follow the chosen format and time zone', function () {
    $at = '2026-11-25T19:46:38Z';
    check((new Prefs())->stamp($at, false, 'hu') === '<time datetime="2026-11-25T19:46:38Z">2026. 11. 25. 19:46 UTC</time>', 'Hungarian format by default for hu');
    check((new Prefs(dateFormat: 'us'))->stamp($at, false, 'hu') === '<time datetime="2026-11-25T19:46:38Z">11/25/2026 7:46 PM UTC</time>', 'a chosen format wins');
    $fixed = (new Prefs(timezone: 'Europe/Budapest'))->stamp($at, false, 'en');
    check($fixed === '<time datetime="2026-11-25T19:46:38Z" data-fixed title="2026-11-25 19:46 UTC">2026-11-25 20:46</time>', $fixed);
    check((new Prefs(timezone: 'Europe/Budapest', dateFormat: 'eu'))->stamp($at, true, 'en') === '<time datetime="2026-11-25T19:46:38Z" data-date data-fixed title="2026-11-25 19:46 UTC">25.11.2026</time>', 'date only');
    $p = Prefs::fromArray(['lang' => 'xx', 'timezone' => 'Mars/Base', 'date_format' => 'nope', 'edit_lang' => '../x', 'start_page' => 'builds']);
    check($p->toArray() === [], 'bad stored values fall back to the defaults');
});

test('i18n: users keep their preferences when re-added, and can change their password', function () {
    $root = install();
    $users = new Users((new App($root))->varDir . '/users.json');
    $users->add('anna', 'first password 1', 'editor');
    $users->setPrefs('Anna', new Prefs(lang: 'hu', timezone: 'Europe/Budapest'));
    $users->add('anna', 'second password 2', 'admin');
    check($users->prefs('anna')->lang === 'hu' && $users->all()['anna']['role'] === 'admin', 'prefs survive a password reset');
    try {
        $users->changePassword('anna', 'wrong one!!', 'third password 3');
        check(false, 'a wrong current password must fail');
    } catch (Lou\LouException) {
    }
    $users->changePassword('anna', 'second password 2', 'third password 3');
    check($users->verify('anna', 'third password 3') === 'admin', 'password changed');
    $users->setPrefs('anna', new Prefs());
    check(!isset($users->all()['anna']['prefs']), 'default prefs are not stored');
});

test('admin: profile switches the whole admin to Hungarian for that user only', function () {
    [$admin, $session, $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $page = $admin->handle(admin_req('GET', 'profile', [], $html));
    check($page->status === 200, 'profile page');
    contains($page->body, '<option value="Europe/Budapest">Europe/Budapest</option>');
    contains($page->body, '<html lang="en">');

    $r = $admin->handle(admin_req('POST', 'profile', ['lang' => 'hu', 'timezone' => 'Europe/Budapest', 'date_format' => '', 'edit_lang' => 'en', 'start_page' => 'review'], $html));
    check($r->status === 303, 'saved');
    $page = $admin->handle(admin_req('GET', 'profile', [], $html))->body;
    contains($page, '<html lang="hu">');
    contains($page, 'A beállításaid elmentve.', 'the notice is in the new language');
    contains($page, '<span>Vezérlőpult</span>', 'menu translated');
    contains($page, 'data-i18n="', 'admin.js strings are handed over');
    contains($page, 'data-date="Y. m. d." data-time="H:i"', 'Hungarian date format for admin.js');
    contains($page, '<option value="Europe/Budapest" selected>');
    $dash = $admin->handle(admin_req('GET', 'dashboard', [], $html))->body;
    contains($dash, 'Legutóbbi beküldések');
    check(!str_contains($dash, 'Latest submissions'), 'no English left on the dashboard');

    $stored = Fs::readJson($app->varDir . '/users.json')['bence']['prefs'];
    check($stored === ['lang' => 'hu', 'timezone' => 'Europe/Budapest', 'edit_lang' => 'en', 'start_page' => 'review'], json_encode($stored));
    check(str_contains((string) $admin->handle(admin_req('GET', 'edit', [], $html))->body, 'data-lang="en"'), 'the editor opens in the chosen content language');

    // the other user still sees English
    $session->set('user', 'kliens');
    $session->set('sv', (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'));
    $session->set('role', 'editor');
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, 'Latest submissions');

    check($admin->handle(admin_req('POST', 'profile', ['timezone' => 'Mars/Base'], $html))->status === 200
        && !str_contains(json_encode(Fs::readJson($app->varDir . '/users.json')['kliens']), 'Mars'), 'unknown time zones are refused');
});

test('admin: dark mode follows the device until the user picks Light or Dark on Profile', function () {
    [$admin, $session, $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $page = $admin->handle(admin_req('GET', 'profile', [], $html))->body;
    contains($page, '<html lang="en">', 'no theme attribute: admin.css follows prefers-color-scheme');
    contains($page, '<meta name="color-scheme" content="light dark">');
    contains($page, '<option value="" selected>Same as this device</option>');

    check($admin->handle(admin_req('POST', 'profile', ['theme' => 'dark'], $html))->status === 303, 'saved');
    check(Fs::readJson($app->varDir . '/users.json')['bence']['prefs'] === ['theme' => 'dark'], 'stored');
    foreach (['dashboard', 'review', 'edit', 'profile'] as $route) {
        $body = $admin->handle(admin_req('GET', $route, [], $html))->body;
        contains($body, '<html lang="en" data-theme="dark">', "$route is drawn dark from the first paint");
        contains($body, '<meta name="color-scheme" content="dark">', $route);
    }
    contains($admin->handle(admin_req('GET', 'profile', [], $html))->body, '<option value="dark" selected>Dark</option>');

    $admin->handle(admin_req('POST', 'profile', ['theme' => 'light'], $html));
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, '<html lang="en" data-theme="light">', 'light overrides a dark device');

    // only this user is affected, and unknown values fall back to the device setting
    $session->set('user', 'kliens');
    $session->set('sv', (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'));
    $session->set('role', 'editor');
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, '<html lang="en">');
    $admin->handle(admin_req('POST', 'profile', ['theme' => 'neon"><script>'], $html));
    check(!isset(Fs::readJson($app->varDir . '/users.json')['kliens']['prefs']['theme']), 'unknown theme not stored');
    check(Prefs::fromArray(['theme' => 'sepia'])->theme === '' && Prefs::fromArray(['theme' => 'dark'])->theme === 'dark', 'fromArray');
});

test('admin: a colour theme from Profile is drawn from the first paint, together with light or dark', function () {
    [$admin, $session, $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    $page = $admin->handle(admin_req('GET', 'profile', [], $html))->body;
    check(!str_contains($page, 'data-accent='), 'Blue is the default and needs no attribute');
    contains($page, '<input type="radio" name="accent" value="" checked>');
    foreach (Prefs::ACCENTS as $accent) {
        contains($page, '<input type="radio" name="accent" value="' . $accent . '">', "$accent offered");
    }

    $admin->handle(admin_req('POST', 'profile', ['accent' => 'purple', 'theme' => 'dark'], $html));
    check(Fs::readJson($app->varDir . '/users.json')['bence']['prefs'] === ['theme' => 'dark', 'accent' => 'purple'], 'stored');
    foreach (['dashboard', 'review', 'edit', 'profile'] as $route) {
        contains($admin->handle(admin_req('GET', $route, [], $html))->body, '<html lang="en" data-theme="dark" data-accent="purple">', $route);
    }
    contains($admin->handle(admin_req('GET', 'profile', [], $html))->body, '<input type="radio" name="accent" value="purple" checked>');

    $admin->handle(admin_req('POST', 'profile', ['accent' => 'teal'], $html));
    contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, '<html lang="en" data-accent="teal">', 'with the device setting');

    $session->set('user', 'kliens');
    $session->set('sv', (new \Lou\Admin\Users($app->varDir . '/users.json'))->sessionVersion('kliens'));
    $session->set('role', 'editor');
    check(!str_contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, 'data-accent='), 'other users keep Blue');
    $admin->handle(admin_req('POST', 'profile', ['accent' => 'pink"><script>'], $html));
    check(!isset(Fs::readJson($app->varDir . '/users.json')['kliens']['prefs']['accent']), 'unknown theme not stored');
    check(Prefs::fromArray(['accent' => 'blue'])->accent === '' && Prefs::fromArray(['accent' => 'graphite'])->accent === 'graphite', 'fromArray');
});

test('admin css: the dark palette redefines every light colour token, and every text colour meets WCAG AAA (7:1) in every colour theme', function () {
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    preg_match('/^:root\{(.*?)\}/ms', $css, $light);
    preg_match('/:root:not\(\[data-theme=light\]\)\{(.*?)\}\}/s', $css, $device);
    preg_match('/:root\[data-theme=dark\]\{(.*?)\}/s', $css, $chosen);
    check(isset($light[1], $device[1], $chosen[1]), 'three palette blocks');
    $names = static fn (string $block): array => preg_match_all('/(--[a-z-]+):\s*#/', $block, $m) ? $m[1] : [];
    $colours = $names($light[1]);
    check(count($colours) > 30, 'light palette found');
    check($names($device[1]) === $colours, 'device-dark block lists the same colour tokens: ' . implode(' ', array_diff($colours, $names($device[1]))));
    check(trim($device[1]) === trim($chosen[1]), 'both dark blocks are identical');

    // WCAG AAA: text needs 7:1 against every background it is drawn on, in both palettes
    $lum = static function (string $hex): float {
        $hex = ltrim($hex, '#');
        $hex = strlen($hex) === 3 ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex;
        $c = array_map(static fn (string $p): float => ($v = hexdec($p) / 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, str_split($hex, 2));
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    $pairs = [
        'ink' => ['card', 'bg', 'field', 'stripe', 'row-hover', 'btn-bg', 'code-bg', 'chip'],
        'muted' => ['card', 'bg', 'field', 'stripe', 'row-hover', 'btn-bg', 'code-bg', 'chip'],
        'accent' => ['card', 'bg', 'btn-bg', 'btn-hover', 'stripe', 'row-hover', 'code-bg'],
        'accent-dark' => ['card', 'btn-hover'], 'on-accent' => ['accent', 'accent-dark', 'ok'],
        'ok' => ['ok-bg', 'card'], 'warn' => ['warn-bg', 'card'], 'err' => ['err-bg', 'card', 'bg'],
        'ins-ink' => ['ok-bg'], 'del-ink' => ['err-bg'], 'serp-ink' => ['card'], 'serp-link' => ['card'],
        'side-ink' => ['side', 'side-hover', 'side-sub'], 'brand' => ['bg'],
    ];
    $tokens = static fn (string $block): array => preg_match_all('/--([a-z-]+):#([0-9a-f]{3,6})\b/', $block, $m) ? array_combine($m[1], $m[2]) : [];
    $palettes = ['blue light' => $tokens($light[1]), 'blue dark' => $tokens($chosen[1])];
    // every colour theme overrides the same tokens in light and dark, its two dark blocks match, and each mix is checked below
    foreach (Prefs::ACCENTS as $accent) {
        $q = preg_quote($accent, '/');
        preg_match('/^:root\[data-accent=' . $q . '\]\{(.*?)\}/ms', $css, $l);
        preg_match('/:root\[data-accent=' . $q . '\]:not\(\[data-theme=light\]\)\{(.*?)\}\}/s', $css, $dd);
        preg_match('/:root\[data-accent=' . $q . '\]\[data-theme=dark\]\{(.*?)\}/s', $css, $dc);
        check(isset($l[1], $dd[1], $dc[1]), "$accent has a light block and two dark blocks");
        check(trim($dd[1]) === trim($dc[1]), "$accent: both dark blocks are identical");
        check(array_keys($tokens($l[1])) === array_keys($tokens($dc[1])), "$accent: light and dark override the same tokens");
        check(array_diff_key($tokens($l[1]), $palettes['blue light']) === [], "$accent only overrides existing tokens");
        $palettes["$accent light"] = $tokens($l[1]) + $palettes['blue light'];
        $palettes["$accent dark"] = $tokens($dc[1]) + $palettes['blue dark'];
    }
    check(count($palettes) === 2 + 2 * count(Prefs::ACCENTS), 'every theme in light and dark');
    foreach ($palettes as $name => $tok) {
        $tok += ['white' => 'fff'];
        $low = [];
        foreach ($pairs + ['white' => ['side-active', 'side-hover']] as $fg => $bgs) {
            foreach ($bgs as $bg) {
                [$a, $b] = [$lum($tok[$fg]), $lum($tok[$bg])];
                $ratio = (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
                if ($ratio < 7) {
                    $low[] = sprintf('%s on %s %.2f', $fg, $bg, $ratio);
                }
            }
        }
        check($low === [], "$name palette meets 7:1: " . implode(', ', $low));
    }
});

test('admin: login opens the start page, and the login page follows the site or browser language', function () {
    [$admin, $session, $app] = admin_setup(loggedIn: false);
    (new Users($app->varDir . '/users.json'))->setPrefs('bence', new Prefs(startPage: 'pages'));
    $r = $admin->handle(admin_req('POST', 'login', ['user' => 'bence', 'password' => 'correct horse battery']));
    check($r->status === 303 && str_ends_with((string) ($r->headers['Location'] ?? ''), '?r=pages'), json_encode($r->headers));

    [$anon, , $app2] = admin_setup(loggedIn: false);
    $login = fn (string $accept) => $anon->handle(admin_req('GET', 'login', [], ['headers' => ['accept' => 'text/html', 'accept-language' => $accept]]))->body;
    contains($login('hu-HU,hu;q=0.9'), 'Felhasználónév', 'browser language');
    contains($login('de'), 'User name', 'English when nothing fits');
    Fs::writeJson($app2->varDir . '/settings.json', ['admin_language' => 'hu']);
    [$anon2] = [new Lou\Admin\AdminApp(new App(dirname($app2->varDir)), new Lou\Db\Database((new App(dirname($app2->varDir)))->databaseFile()), new Lou\Admin\ArraySession([]))];
    contains($anon2->handle(admin_req('GET', 'login', [], ['headers' => ['accept' => 'text/html', 'accept-language' => 'en']]))->body, 'Felhasználónév', 'the site language wins over the browser');
});

test('admin: admins set the site-wide admin language; every user can change their own password', function () {
    [$admin, , $app] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    check($admin->handle(admin_req('POST', 'admin-language', ['admin_language' => 'hu'], $html))->status === 303, 'saved');
    check((Fs::readJson($app->varDir . '/settings.json')['admin_language'] ?? '') === 'hu', 'stored in var/settings.json');
    check($admin->handle(admin_req('POST', 'admin-language', ['admin_language' => 'xx'], $html))->status === 200, 'unknown language refused');
    [$editor, , $app2] = admin_setup('editor');
    check($editor->handle(admin_req('POST', 'admin-language', ['admin_language' => 'hu'], $html))->status === 403, 'editors cannot');

    $r = $editor->handle(admin_req('POST', 'password', ['current_password' => 'kliens-jelszo-12', 'new_password' => 'uj jelszo 12345', 'new_password2' => 'uj jelszo 12345'], $html));
    check($r->status === 303 && (new Users($app2->varDir . '/users.json'))->verify('kliens', 'uj jelszo 12345') === 'editor', 'password changed');
    $r = $editor->handle(admin_req('POST', 'password', ['current_password' => 'nope', 'new_password' => 'x1234567890', 'new_password2' => 'x1234567890'], $html));
    contains($r->body, 'The current password is wrong.');
    $r = $editor->handle(admin_req('POST', 'password', ['current_password' => 'uj jelszo 12345', 'new_password' => 'a1234567890', 'new_password2' => 'b1234567890'], $html));
    contains($r->body, 'The two new passwords are not the same.');
});

test('cli: user add --lang sets the admin language, and user list shows it', function () {
    $root = install();
    $lou = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/lou');
    exec("$lou user add anna --lang=hu --password='hosszu jelszo 1' --root=" . escapeshellarg($root) . ' 2>&1', $out, $code);
    check($code === 0, implode("\n", $out));
    check((new Users("$root/var/users.json"))->prefs('anna')->lang === 'hu', 'lang stored');
    exec("$lou user list --root=" . escapeshellarg($root) . ' 2>&1', $list);
    check((bool) preg_match('/^anna\s+editor\s+hu\s/m', implode("\n", $list)), implode("\n", $list));
    exec("$lou user add bob --lang=xx --password='hosszu jelszo 1' --root=" . escapeshellarg($root) . ' 2>&1', $out2, $code2);
    check($code2 !== 0 && !isset((new Users("$root/var/users.json"))->all()['bob']), 'unknown languages are refused before the user is created');
});

test('admin: the editor\'s undo labels and item errors follow the admin language', function () {
    [$admin, , $app] = admin_setup();
    (new Users($app->varDir . '/users.json'))->setPrefs('bence', new Prefs(lang: 'hu'));
    $r = $admin->handle(admin_req('POST', 'save', ['page' => 'about', 'lang' => 'hu', 'field' => 'title', 'type' => 'text', 'value' => 'Rólunk 2']));
    check(json_decode($r->body, true)['history']['undo'] === 'Szövegszerkesztés', $r->body);
    $r = $admin->handle(admin_req('POST', 'undo', ['page' => 'about', 'lang' => 'hu']));
    check(json_decode($r->body, true)['done']['label'] === 'Szövegszerkesztés', $r->body);
    $r = $admin->handle(admin_req('POST', 'undo', ['page' => 'about', 'lang' => 'hu']));
    check($r->status === 422 && json_decode($r->body, true)['message'] === 'Ezen az oldalon nincs mit visszavonni', $r->body);
});
