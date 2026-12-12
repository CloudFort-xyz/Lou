<?php
/**
 * The admin's side menu (rendered by layout.php, see Lou\Admin\Menu for the keys).
 * To add a sub-page, add a line to the section's 'children'. The first sub-page is where the section's own link goes.
 *
 * @var Lou\Admin\I18n $t
 * @var int $staged
 * @var bool $updateAvailable
 * @var list<array<string, mixed>> $pluginMenu items from Lou\Plugin\Registry::menuItem()
 * @var int $newProblems
 * @var list<array{id: string, label: string, singular: string, taxonomies: array<string, string>}> $collectionMenu
 */
return [
    // like WordPress: Updates sits under Dashboard, and both show a badge when a new version is out
    // Problems too: what went wrong on the site, with a badge for the ones nobody has looked at
    ['route' => 'dashboard', 'label' => $t->plain('Dashboard'), 'icon' => 'home', 'count' => (int) !empty($updateAvailable) + (int) ($newProblems ?? 0),
        'title' => empty($updateAvailable) && !empty($newProblems) ? $t->plain('{n} new problem|{n} new problems', ['n' => (int) $newProblems]) : $t->plain('Update available'), 'children' => [
        ['route' => 'dashboard', 'label' => $t->plain('Home')],
        ['route' => 'updates', 'label' => $t->plain('Updates'), 'role' => 'admin', 'count' => (int) !empty($updateAvailable), 'title' => $t->plain('Update available')],
        ['route' => 'site-health', 'label' => $t->plain('Site health'), 'role' => 'admin', 'count' => (int) ($newProblems ?? 0), 'title' => $t->plain('{n} new problem|{n} new problems', ['n' => (int) ($newProblems ?? 0)])],
    ]],
    ['route' => 'pages', 'label' => $t->plain('Pages'), 'icon' => 'file', 'children' => [
        ['route' => 'pages', 'label' => $t->plain('All pages'), 'match' => ['page-new']],
        ['route' => 'site-menu', 'label' => $t->plain('Menu')],
        ['route' => 'site-details', 'label' => $t->plain('Site details')],
        ['route' => 'share-links', 'label' => $t->plain('Shared links'), 'role' => 'admin'],
    ]],
    // each collection (SPEC 4.1) is a section of its own, like WordPress's Posts: its entries, a new one, its taxonomies
    ...array_map(static fn (array $c): array => ['route' => 'entries&collection=' . $c['id'], 'label' => $c['label'], 'icon' => 'stack', 'children' => [
        ['route' => 'entries&collection=' . $c['id'], 'label' => $t->plain('All entries'), 'match' => ['entry&collection=' . $c['id']]],
        ['route' => 'entry&collection=' . $c['id'] . '&new=1', 'label' => $t->plain('Add new')],
        ...array_map(static fn (string $id, string $label): array => ['route' => 'terms&taxonomy=' . $id . '&collection=' . $c['id'], 'label' => $label],
            array_keys($c['taxonomies']), array_values($c['taxonomies'])),
    ]], $collectionMenu ?? []),
    // like WordPress's Media: every uploaded file, by type and (virtual) folder
    ['route' => 'media', 'label' => $t->plain('Media'), 'icon' => 'image', 'children' => [
        ['route' => 'media', 'label' => $t->plain('Library'), 'match' => ['media-item']],
        ['route' => 'media-cleanup', 'label' => $t->plain('Clean up')],
    ]],
    ['route' => 'review', 'label' => $t->plain('Review'), 'icon' => 'check', 'count' => $staged, 'title' => $t->plain('{n} staged', ['n' => $staged])],
    // History: undo a single file through the draft, or (admins) put a whole earlier live site back right away
    ['route' => 'history', 'label' => $t->plain('History'), 'icon' => 'clock', 'children' => [
        ['route' => 'history', 'label' => $t->plain('Changes'), 'match' => ['history-entry']],
        ['route' => 'builds', 'label' => $t->plain('Undo a publish'), 'role' => 'admin'],
    ]],
    // what enabled plugins add (Forms: submissions with an unread badge, subscribers), between two lines
    ...(!empty($pluginMenu) ? ['-', ...$pluginMenu] : []),
    '-',
    // assistants are listed under Users: they are the site's other editors
    ['route' => 'users', 'label' => $t->plain('Users'), 'icon' => 'users', 'role' => 'admin', 'children' => [
        ['route' => 'users', 'label' => $t->plain('All users'), 'match' => ['user']],
        ['route' => 'assistants', 'label' => $t->plain('AI assistants')],
    ]],
    ['route' => 'theme', 'label' => $t->plain('Theme'), 'icon' => 'brush', 'role' => 'admin', 'children' => [
        ['route' => 'theme', 'label' => $t->plain('Themes'), 'match' => ['design-upload']],
        ['route' => 'custom-css', 'label' => $t->plain('Custom CSS')],
    ]],
    ['route' => 'backups', 'label' => $t->plain('Backups'), 'icon' => 'archive', 'role' => 'admin', 'children' => [
        ['route' => 'backups', 'label' => $t->plain('All backups'), 'match' => ['download']],
        ['route' => 'backup-new', 'label' => $t->plain('Create backup')],
        ['route' => 'backup-restore', 'label' => $t->plain('Restore a backup')],
        ['route' => 'backup-cleanup', 'label' => $t->plain('Clean up backups')],
    ]],
    ['route' => 'settings', 'label' => $t->plain('Settings'), 'icon' => 'gear', 'role' => 'admin', 'count' => (int) ($pluginUpdateCount ?? 0),
        'title' => $t->plain('{n} plugin update|{n} plugin updates', ['n' => (int) ($pluginUpdateCount ?? 0)]), 'children' => [
        ['route' => 'settings', 'label' => $t->plain('General')],
        ['route' => 'maintenance', 'label' => $t->plain('Maintenance mode')], // also the way in on phones, where the top bar switch shows only while it is on
        ['route' => 'email', 'label' => $t->plain('Email')],
        ['route' => 'search-engines', 'label' => $t->plain('Search engines')],
        ['route' => 'redirects', 'label' => $t->plain('Redirects'), 'match' => ['redirects-import']],
        ['route' => 'code', 'label' => $t->plain('Custom code')],
        ['route' => 'security', 'label' => $t->plain('Security')],
        ['route' => 'mcp', 'label' => $t->plain('MCP')],
        ['route' => 'spam-protection', 'label' => $t->plain('Spam protection')],
        ['route' => 'plugins', 'label' => $t->plain('Plugins'), 'match' => ['plugin', 'plugin-remove'], 'count' => (int) ($pluginUpdateCount ?? 0),
            'title' => $t->plain('{n} plugin update|{n} plugin updates', ['n' => (int) ($pluginUpdateCount ?? 0)])],
    ]],
    '-',
    ['route' => 'profile', 'label' => $t->plain('Profile'), 'icon' => 'user'],
];
