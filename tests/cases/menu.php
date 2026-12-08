<?php

declare(strict_types=1);

use Lou\Admin\Menu;

function menu_fixture(): array
{
    return [
        ['route' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'home'],
        '-',
        ['route' => 'backups', 'label' => 'Backups', 'icon' => 'archive', 'role' => 'admin', 'children' => [
            ['route' => 'backups', 'label' => 'All backups', 'match' => ['download']],
            ['route' => 'backups&step=create', 'label' => 'Create backup'],
            ['route' => 'backups&step=restore', 'label' => 'Restore a backup'],
        ]],
        ['route' => 'users', 'label' => 'Users', 'icon' => 'users', 'children' => [
            ['route' => 'users', 'label' => 'All users', 'role' => 'admin', 'match' => ['user']],
            ['route' => 'profile', 'label' => 'Profile'],
        ]],
        '-',
        ['route' => 'settings', 'label' => 'Settings', 'icon' => 'gear', 'role' => 'admin'],
    ];
}

/** @return array<string, array<string, mixed>> visible entries by label */
function menu_by_label(array $menu): array
{
    $out = [];
    foreach ($menu as $item) {
        if ($item !== '-') {
            $out[$item['label']] = $item;
            foreach ($item['children'] as $c) {
                $out[$c['label']] = $c;
            }
        }
    }
    return $out;
}

test('menu: sections link to their first sub-page and open while one of them is shown', function () {
    $m = menu_by_label(Menu::build(menu_fixture(), 'admin', ['r' => 'dashboard']));
    check($m['Dashboard']['current'] && $m['Dashboard']['href'] === 'r=dashboard', 'dashboard is current');
    check(!$m['Backups']['open'] && !$m['Backups']['current'] && $m['Backups']['href'] === 'r=backups', 'backups is closed and links to its first sub-page');
    check($m['Create backup']['href'] === 'r=backups&step=create', 'sub-pages can carry query values');

    $m = menu_by_label(Menu::build(menu_fixture(), 'admin', ['r' => 'backups', 'step' => 'restore']));
    check($m['Backups']['open'] && !$m['Backups']['current'], 'the section opens, its own link is not "the" page');
    check($m['Restore a backup']['current'] && !$m['All backups']['current'] && !$m['Create backup']['current'], 'the most specific sub-page wins');
    check(!$m['Dashboard']['current'], 'only one current page');

    $m = menu_by_label(Menu::build(menu_fixture(), 'admin', ['r' => 'download']));
    check($m['Backups']['open'] && $m['All backups']['current'], 'extra routes in match count as the sub-page');
    $m = menu_by_label(Menu::build(menu_fixture(), 'admin', ['r' => 'backups', 'step' => 'nonsense']));
    check($m['All backups']['current'], 'unknown query values fall back to the plain sub-page');
});

test('menu: roles hide entries; a section left with one sub-page becomes a plain item; separators stay tidy', function () {
    $menu = Menu::build(menu_fixture(), 'contributor', ['r' => 'profile']);
    $m = menu_by_label($menu);
    check(!isset($m['Backups']) && !isset($m['Settings']) && !isset($m['All users']), 'admin-only entries are gone');
    check($m['Users']['children'] === [] && $m['Users']['href'] === 'r=profile' && $m['Users']['current'], 'one visible sub-page: plain link to it, current there');
    check(!in_array('-', [$menu[0], end($menu)], true), 'no separator at either end');
    foreach ($menu as $k => $item) {
        check(!($item === '-' && ($menu[$k + 1] ?? null) === '-'), 'no double separators');
    }
    check(Menu::build([['route' => 'x', 'label' => 'X', 'icon' => 'home', 'children' => [['route' => 'x', 'label' => 'X', 'role' => 'admin']]]], 'editor', ['r' => 'x']) === [],
        'a section with no visible sub-page is hidden');
});

test('menu: the admin sidebar shows sub-pages, opens the current section and marks the page', function () {
    [$admin] = admin_setup();
    $page = $admin->handle(admin_req('GET', 'updates', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, '<li class="has-sub open"><a href="/_lou/admin.php?r=dashboard"><svg', 'Updates lives under Dashboard, like WordPress');
    contains($page, '<a href="/_lou/admin.php?r=updates" aria-current="page"><span>Updates</span>', 'Updates is current');
    contains($page, '<ul class="sub" aria-label="Pages">', 'other sections still list their sub-pages (shown on hover)');
    check(substr_count($page, 'aria-current="page"') === 1, 'exactly one current link');
    foreach (['email' => 'Email', 'search-engines' => 'Search engines', 'redirects' => 'Redirects', 'code' => 'Custom code', 'security' => 'Security'] as $route => $label) {
        $page = $admin->handle(admin_req('GET', $route, [], ['headers' => ['accept' => 'text/html']]))->body;
        contains($page, '<li class="has-sub open"><a href="/_lou/admin.php?r=settings"><svg', "$route opens Settings");
        contains($page, "?r=$route\" aria-current=\"page\"><span>$label</span>", "$route is the current sub-page");
    }

    $page = $admin->handle(admin_req('GET', 'theme', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, '<li class="has-sub open"><a href="/_lou/admin.php?r=theme"><svg', 'Theme is a section');
    contains($page, '?r=theme" aria-current="page"><span>Themes</span>', 'its first sub-page lists the themes');
    contains($page, '?r=custom-css"><span>Custom CSS</span>', 'Custom CSS sits under Theme');
    $page = $admin->handle(admin_req('GET', 'custom-css', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, '?r=custom-css" aria-current="page"><span>Custom CSS</span>');

    $page = $admin->handle(admin_req('GET', 'builds', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, '<li class="has-sub open"><a href="/_lou/admin.php?r=history"><svg', 'Undo a publish (builds) lives under History');
    contains($page, '?r=builds" aria-current="page"><span>Undo a publish</span>');
    check(!str_contains($page, 'Shared preview links'), 'share links have their own page now');
    $page = $admin->handle(admin_req('GET', 'share-links', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, '<h1>Shared preview links</h1>');
    contains($page, '?r=share-links" aria-current="page"><span>Shared links</span>', 'Shared links is a Pages sub-page');
    $r = $admin->handle(admin_req('POST', 'revoke', ['token' => str_repeat('a', 32)]));
    check(str_ends_with((string) ($r->headers['Location'] ?? ''), '?r=share-links'), 'revoking returns to Shared links: ' . json_encode($r->headers));

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'share-links'))->status === 403, 'share links are admin-only');
    $page = $editor->handle(admin_req('GET', 'history', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, '<li><a href="/_lou/admin.php?r=history" aria-current="page"><svg', 'editors only have Changes, so History is a plain item');

    [$contributor] = admin_setup('contributor');
    $page = $contributor->handle(admin_req('GET', 'site-details', [], ['headers' => ['accept' => 'text/html']]))->body;
    contains($page, '?r=site-details" aria-current="page"><span>Site details</span>');
    check(!str_contains($page, '?r=updates') && !str_contains($page, '?r=assistants'), 'contributors do not see admin sub-pages');
});

test('menu: the side menu scrolls with the page on wide screens and on its own when it slides in; flyouts fit the window', function () {
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    $js = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.js');
    check(preg_match('/^\.sidebar\{[^}]*overflow-y:auto[^}]*scrollbar-width:none/m', $css) === 1, 'the menu scrolls on its own, without a scroll bar');
    contains($css, '.sidebar::-webkit-scrollbar,.sidebar .sub::-webkit-scrollbar{display:none}', 'no scroll bar in older Chromium/Safari either');
    check(preg_match('/@media\(min-width:50\.01rem\)\{\s*\.sidebar\{position:absolute;bottom:auto;overflow:visible\}/', $css) === 1, 'wide screens: the menu is in the page, so a tall menu makes the page taller and scrolls with it, like WordPress');
    contains($css, 'body.shell{background:linear-gradient(to right,var(--side) var(--side-w)', 'the menu column is drawn down the whole page');
    contains($js, "window.addEventListener('scroll', follow", 'a showing flyout follows its item when the page scrolls');
    check(preg_match('/:is\(:hover,:focus-within\)>\.sub\{([^}]*)\}/', $css, $m) === 1, 'flyout rule');
    foreach (['position:fixed', 'top:var(--sub-top,auto)', 'max-height:calc(100vh - var(--top-h) - 1rem)', 'overflow-y:auto', 'scrollbar-width:none'] as $rule) {
        contains($m[1], $rule, 'the flyout escapes the scrolling menu, is placed by admin.js and scrolls inside when too tall');
    }
    contains($js, "sub.style.setProperty('--sub-top'", 'admin.js moves a flyout up so it ends inside the window (CSSOM, allowed by the CSP)');
    check(!str_contains($js, "setAttribute('style'"), 'no style attributes: the admin CSP forbids them');
});
