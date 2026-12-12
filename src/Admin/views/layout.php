<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
// the side menu is declared in _menu.php; Menu::build() keeps what this role sees and marks the current page
// Small stroke icons (24×24 viewBox), drawn with currentColor so they follow the menu colours.
$icons = [
    'home'    => '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
    'layout'  => '<rect x="3" y="4" width="18" height="16" rx="1"/><path d="M3 8h18M3 16h18"/>',
    'file'    => '<path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4"/><path d="M9 12h6M9 16h6"/>',
    'image'   => '<rect x="3" y="4" width="18" height="16" rx="1"/><circle cx="9" cy="10" r="2"/><path d="M3 18l5-5 4 4 3-3 6 6"/>',
    'check'   => '<path d="M4 12l5 5L20 6"/>',
    'clock'   => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'inbox'   => '<path d="M3 13l3-8h12l3 8v6H3z"/><path d="M3 13h5l1 3h6l1-3h5"/>',
    'mail'    => '<rect x="3" y="5" width="18" height="14" rx="1"/><path d="M3 7l9 6 9-6"/>',
    'spark'   => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5L18 18M6 18l2.5-2.5M15.5 8.5L18 6"/>',
    'archive' => '<rect x="3" y="4" width="18" height="4"/><path d="M5 8v12h14V8"/><path d="M10 12h4"/>',
    'gear'    => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
    'brush'   => '<path d="M14.5 4.5l5 5L11 18l-5-5z"/><path d="M6 13c-2 0-3 1.5-3 3.5S2 20 2 20s3 .5 5-1 1.5-3 1.5-3"/>',
    'download' => '<path d="M12 4v11M7 10l5 5 5-5"/><path d="M4 19h16"/>',
    'ext'     => '<path d="M14 4h6v6M20 4l-9 9"/><path d="M18 14v6H4V6h6"/>',
    'menu'    => '<path d="M4 6h16M4 12h16M4 18h16"/>',
    'stack'   => '<rect x="4" y="3" width="16" height="6" rx="1"/><rect x="4" y="11" width="16" height="6" rx="1"/><path d="M6 21h12"/>',
    'user'    => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/>',
    'users'   => '<circle cx="9" cy="8" r="3.5"/><path d="M2 20c0-3.5 3-5.5 7-5.5s7 2 7 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.5c2.4.6 4 2.4 4 5.5"/>',
];
$menu = Lou\Admin\Menu::build(require __DIR__ . '/_menu.php', (string) ($role ?? ''), $requestQuery ?? ['r' => $route]);
$svg = static fn (string $name): string => '<svg class="ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $icons[$name] . '</svg>';
$siteUrl = rtrim((string) ($baseUrl ?? ''), '/') . '/';
// in maintenance mode the site link hands out a pass, so signed-in people still see the live site (AdminApp::siteLink())
$siteLink = !empty($siteLink) ? $siteLink : (!empty($maintenance) ? $maintenance['siteUrl'] : $siteUrl);
// the admin's frame (menu, notices) for signed-in people; oauth.php's sign-in screens show none of it
$shell = !empty($user) && empty($flow);
?>
<!doctype html>
<html lang="<?= $e($uiLang) ?>"<?php if (!empty($theme)): ?> data-theme="<?= $e($theme) ?>"<?php endif ?><?php if (!empty($accent)): ?> data-accent="<?= $e($accent) ?>"<?php endif ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="<?= $e(!empty($theme) ? $theme : 'light dark') ?>">
<title><?= $e($title) ?> · <?= $e($siteName) ?> · Lou</title>
<?php // the live site's own icon when it has one (Lou\Build\SiteIcon), Lou's otherwise ?>
<link rel="icon" href="<?= $e($tabIcon['href'] ?? $endpoint . '/icon.svg') ?>" type="<?= $e($tabIcon['type'] ?? 'image/svg+xml') ?>">
<link rel="stylesheet" href="<?= $e($endpoint) ?>/admin.css">
<?php if (!empty($refreshUrl)): ?><noscript><meta http-equiv="refresh" content="1;url=<?= $e($refreshUrl) ?>"></noscript><?php endif ?>
</head>
<body class="<?= $shell ? 'shell' : 'guest' ?>" data-csrf="<?= $e($csrf) ?>" data-self="<?= $e($self) ?>" data-date="<?= $e($datePatterns[0]) ?>" data-time="<?= $e($datePatterns[1]) ?>" data-image-max="<?= (int) ($imageMax ?? 1920) ?>"<?= !empty($updateCheckDue) ? ' data-update-check' : '' ?><?php if ($t->js()): ?> data-i18n="<?= $e(json_encode($t->js(), JSON_UNESCAPED_UNICODE)) ?>"<?php endif ?>>
<?php if ($shell): ?>
<header class="topbar">
  <button class="topbar-toggle" type="button" id="menu-toggle" aria-controls="sidebar" aria-expanded="false"><?= $svg('menu') ?><span class="sr"><?= $t('Menu') ?></span></button>
  <a class="topbar-brand" href="<?= $self ?>?r=dashboard" title="<?= $t('Dashboard') ?>"><img class="brand-icon" src="<?= $e($endpoint) ?>/icon.svg" alt="" width="20" height="20"><?= \Lou\Admin\Brand::wordmark() ?></a>
  <a class="topbar-site" href="<?= $e($siteLink) ?>" target="_blank" rel="noopener"><?= $e($siteName) ?> <?= $svg('ext') ?><span class="sr"><?= $t('(opens the live site)') ?></span></a>
  <?php if ($staged || $drafted): ?>
    <a class="topbar-status" href="<?= $self ?>?r=review"><?= $staged ? $t('{n} staged', ['n' => $staged]) : $t('Draft') ?><span class="hide-sm"><?= $staged ? ',&nbsp;' . $t('waiting to publish') : '&nbsp;' . $t('not submitted') ?></span></a>
  <?php endif ?>
  <?php if (!empty($maintenance)): ?>
    <?php $maintTitle = $t('The site is down for visitors: they see the maintenance page.') ?>
    <?php if ($role === 'admin'): ?>
      <a class="topbar-maint is-on" href="<?= $self ?>?r=maintenance" title="<?= $maintTitle ?>"><span class="switch" aria-hidden="true"></span><span class="maint-label"><span class="label-long"><?= $t('Maintenance on') ?></span><span class="label-short"><?= $t('Maintenance') ?></span></span></a>
    <?php else: ?>
      <span class="topbar-maint is-on" title="<?= $maintTitle ?>"><span class="switch" aria-hidden="true"></span><span class="maint-label"><span class="label-long"><?= $t('Maintenance on') ?></span><span class="label-short"><?= $t('Maintenance') ?></span></span></span>
    <?php endif ?>
  <?php elseif ($role === 'admin'): ?>
    <a class="topbar-maint" href="<?= $self ?>?r=maintenance" title="<?= $t('Take the site down for visitors for a while') ?>"><span class="switch" aria-hidden="true"></span><?= $t('Maintenance') ?></a>
  <?php endif ?>
  <?php if (!empty($mcpState) && ($mcpState['enabled'] || $role === 'admin')): $mcpOn = $mcpState['enabled']; ?>
    <?php // MCP status (Settings → MCP), the same switch as maintenance: admins click it for Settings → MCP; editors only see it while it is on ?>
    <span class="topbar-mcp<?= $mcpOn ? ' is-on' : '' ?>">
      <?php $label = '<span class="switch" aria-hidden="true"></span><span class="label-long">' . $t('MCP access') . '</span><span class="label-short">MCP</span><span class="sr">: ' . ($mcpOn ? $t('On') : $t('Off')) . '</span>'
          . ($mcpOn && $mcpState['until'] ? '<span class="hide-sm">&nbsp;' . $t('until {!time}', ['time' => $time($mcpState['until'])]) . '</span>' : ''); ?>
      <?php if ($role === 'admin'): ?>
        <a href="<?= $self ?>?r=mcp" title="<?= $mcpOn ? $t('Assistants can connect to this site. Click for MCP settings.') : $t('Assistants can\'t connect to this site. Click for MCP settings.') ?>"><?= $label ?></a>
      <?php else: ?>
        <span class="topbar-mcp-label" title="<?= $t('Assistants can connect to this site.') ?>"><?= $label ?></span>
      <?php endif ?>
    </span>
  <?php endif ?>
  <span class="topbar-spacer"></span>
  <a class="topbar-user" href="<?= $self ?>?r=profile" title="<?= $t('Your profile and preferences') ?>"><span class="hide-sm"><?= $t('Signed in as') ?> </span><strong><?= $e($user) ?></strong> <span class="topbar-role"><?= $e(mb_strtolower($roleName($role))) ?></span></a>
  <form method="post" action="<?= $self ?>?r=logout" class="inline">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <button class="topbar-btn" type="submit"><?= $t('Log out') ?></button>
  </form>
</header>
<nav class="sidebar" id="sidebar" aria-label="<?= $t('Admin menu') ?>">
  <ul>
  <?php foreach ($menu as $item):
      if ($item === '-'): ?><li class="sep" role="separator"></li><?php continue; endif;
      $sub = $item['children']; ?>
    <li<?= $sub ? ' class="has-sub' . ($item['open'] ? ' open' : '') . '"' : '' ?>><a href="<?= $self ?>?<?= $e($item['href']) ?>"<?= $item['current'] ? ' aria-current="page"' : '' ?>><?= $svg($item['icon']) ?><span><?= $e($item['label']) ?></span><?php if ($item['count']): ?><span class="count" title="<?= $e($item['title'] ?? '') ?>"><?= $item['count'] ?></span><?php endif ?></a>
    <?php if ($sub): ?>
      <ul class="sub" aria-label="<?= $e($item['label']) ?>">
      <?php foreach ($sub as $c): ?>
        <li><a href="<?= $self ?>?<?= $e($c['href']) ?>"<?= $c['current'] ? ' aria-current="page"' : '' ?>><span><?= $e($c['label']) ?></span><?php if ($c['count']): ?><span class="count" title="<?= $e($c['title'] ?? '') ?>"><?= $c['count'] ?></span><?php endif ?></a></li>
      <?php endforeach ?>
      </ul>
    <?php endif ?></li>
  <?php endforeach ?>
  <?php // phones: the top bar has no room for the account, so Log out sits at the end of the menu ?>
  <li class="sep side-account" role="separator"></li>
  <li class="side-account"><form method="post" action="<?= $self ?>?r=logout">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <button class="side-logout" type="submit"><?= $t('Log out') ?> <small><?= $e($user) ?></small></button>
  </form></li>
  </ul>
</nav>
<?php endif ?>
<main class="<?= $shell ? 'content' : 'wrap' ?>">
<?php if ($shell && !empty($baseUrlMissing) && $route !== 'settings'): ?>
  <div class="notice notice-error"><strong><?= $t('The site address is not set.') ?></strong> <?= $t('The sitemap, search engine links and the bridge URL need it.') ?>
    <?php if ($role === 'admin'): ?><a href="<?= $self ?>?r=settings"><?= $t('Set it in Settings') ?></a>.<?php else: ?><?= $t('Ask an admin to set it under Settings.') ?><?php endif ?></div>
<?php endif ?>
<?php if ($shell && !empty($needsRebuild) && !in_array($route, ['rebuild', 'updates'], true)): ?>
  <div class="notice notice-warn"><strong><?= $t('Lou was updated to {version}.', ['version' => $louVersion]) ?></strong> <?= $t('Rebuild the site once so it uses the new version.') ?>
    <?php if ($role === 'admin'): ?><form method="post" action="<?= $self ?>?r=rebuild" class="inline"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button class="btn" type="submit"><?= $t('Rebuild now') ?></button></form>
    <?php else: ?><?= $t('Ask an admin to rebuild it under Updates.') ?><?php endif ?></div>
<?php endif ?>
<?php if ($shell && !empty($activeJob) && $route !== 'job'): /** @var Lou\Build\Job $activeJob */ ?>
  <?php $jobVars = ['user' => $activeJob->by(), 'percent' => $activeJob->percent()]; $rebuild = $activeJob->kind() === Lou\Build\Job::REBUILD ?>
  <?php if ($activeJob->paused()): ?>
  <div class="notice notice-warn"><strong><?= $rebuild ? $t('A rebuild started by {user} isn\'t finished ({percent}%).', $jobVars) : $t('A publish started by {user} isn\'t finished ({percent}%).', $jobVars) ?></strong>
    <?= $t('The live site is unchanged until it is done.') ?>
    <a class="btn" href="<?= $self ?>?r=job&amp;job=<?= $e($activeJob->id) ?>"><?= $t('Continue') ?></a>
    <form method="post" action="<?= $self ?>?r=job-cancel" class="inline" data-confirm="<?= $t('Stop and throw away this unfinished build? The live site stays as it is.') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="job" value="<?= $e($activeJob->id) ?>"><button class="btn" type="submit"><?= $t('Cancel') ?></button></form></div>
  <?php else: ?>
  <div class="notice"><strong><?= $rebuild ? $t('The site is being rebuilt ({percent}%).', $jobVars) : $t('Changes are being published ({percent}%).', $jobVars) ?></strong>
    <a href="<?= $self ?>?r=job&amp;job=<?= $e($activeJob->id) ?>"><?= $t('Show progress') ?></a></div>
  <?php endif ?>
<?php endif ?>
<?php if (!empty($flash)): ?><div class="notice notice-ok" role="status"><?= $e($flash) ?></div><?php endif ?>
<?= $content ?>
</main>
<script src="<?= $e($endpoint) ?>/admin.js" defer></script>
<?php foreach (Lou\Admin\Scripts::for($content) as $script): ?><script src="<?= $e($endpoint) ?>/<?= $e($script) ?>" defer></script>
<?php endforeach ?>
</body>
</html>
