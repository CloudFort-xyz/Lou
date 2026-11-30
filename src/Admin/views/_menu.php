<?php
/**
 * The admin's side menu (rendered by layout.php, see Lou\Admin\Menu for the keys).
 * To add a sub-page, add a line to the section's 'children'. The first sub-page is where the section's own link goes.
 *
 * @var Lou\Admin\I18n $t
 * @var int $staged
 */
return [
    ['route' => 'dashboard', 'label' => $t->plain('Dashboard'), 'icon' => 'home'],
    ['route' => 'pages', 'label' => $t->plain('Pages'), 'icon' => 'file', 'children' => [
        ['route' => 'pages', 'label' => $t->plain('All pages')],
        ['route' => 'site-details', 'label' => $t->plain('Site details')],
    ]],
    ['route' => 'review', 'label' => $t->plain('Review'), 'icon' => 'check', 'count' => $staged],
    ['route' => 'history', 'label' => $t->plain('History'), 'icon' => 'clock', 'match' => ['history-entry']],
    '-',
    ['route' => 'submissions', 'label' => $t->plain('Submissions'), 'icon' => 'inbox', 'role' => 'editor', 'match' => ['submission']],
    ['route' => 'subscribers', 'label' => $t->plain('Subscribers'), 'icon' => 'mail', 'role' => 'editor'],
    '-',
    // assistants are listed under Users: they are the site's other editors
    ['route' => 'users', 'label' => $t->plain('Users'), 'icon' => 'users', 'role' => 'admin', 'children' => [
        ['route' => 'users', 'label' => $t->plain('All users'), 'match' => ['user']],
        ['route' => 'assistants', 'label' => $t->plain('AI assistants')],
    ]],
    ['route' => 'redirects', 'label' => $t->plain('Redirects'), 'icon' => 'shuffle', 'role' => 'admin'],
    ['route' => 'theme', 'label' => $t->plain('Theme'), 'icon' => 'brush', 'role' => 'admin', 'match' => ['design-upload']],
    ['route' => 'builds', 'label' => $t->plain('Builds'), 'icon' => 'layers', 'role' => 'admin'],
    ['route' => 'backups', 'label' => $t->plain('Backups'), 'icon' => 'archive', 'role' => 'admin', 'children' => [
        ['route' => 'backups', 'label' => $t->plain('All backups'), 'match' => ['download']],
        ['route' => 'backup-new', 'label' => $t->plain('Create backup')],
        ['route' => 'backup-restore', 'label' => $t->plain('Restore a backup')],
    ]],
    ['route' => 'settings', 'label' => $t->plain('Settings'), 'icon' => 'gear', 'role' => 'admin', 'children' => [
        ['route' => 'settings', 'label' => $t->plain('General')],
        ['route' => 'search-engines', 'label' => $t->plain('Search engines')],
        ['route' => 'code', 'label' => $t->plain('Custom code')],
        ['route' => 'security', 'label' => $t->plain('Security')],
        ['route' => 'updates', 'label' => $t->plain('Updates')],
    ]],
    '-',
    ['route' => 'profile', 'label' => $t->plain('Profile'), 'icon' => 'user'],
];
