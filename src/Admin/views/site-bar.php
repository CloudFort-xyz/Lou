<?php
/**
 * The admin bar on the live site (AdminBar, BarEndpoint). Only people signed in to the admin get it, added to the
 * static page by bar.php; its look is in bar.css. Plain links and a <details> menu: no script.
 * @var callable $e
 * @var Lou\Admin\I18n $t
 */
$ico = static fn (string $paths): string => '<svg class="louab-ico" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $paths . '</svg>';
$pending = $staged + $drafted;
?>
<div id="louab" class="louab" role="navigation" aria-label="<?= $t('Admin bar') ?>">
  <a class="louab-item louab-brand" href="<?= $e($admin) ?>?r=dashboard" title="<?= $t('Dashboard') ?>"><img src="<?= $e($icon) ?>" alt="" width="18" height="18"><span class="louab-label"><?= $t('Dashboard') ?></span></a>
  <?php if ($editUrl !== null): ?>
    <a class="louab-item" href="<?= $e($editUrl) ?>"><?= $ico('<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="M13.5 6.5l4 4"/>') ?><span class="louab-label"><?= $t('Edit this page') ?></span></a>
  <?php endif ?>
  <a class="louab-item" href="<?= $e($admin) ?>?r=review" title="<?= $staged ? $t('{n} staged, waiting to publish', ['n' => $staged]) : ($drafted ? $t('Your draft has changes that are not submitted yet') : $t('Nothing waiting to publish')) ?>"><?= $ico('<path d="M4 12l5 5L20 6"/>') ?><span class="louab-label"><?= $t('Review') ?></span><?php if ($pending): ?> <span class="louab-count"><?= $pending ?></span><?php endif ?></a>
  <?php if ($maintenance): ?>
    <?php if ($role === 'admin'): ?>
      <a class="louab-item louab-warn" href="<?= $e($admin) ?>?r=maintenance" title="<?= $t('The site is down for visitors: they see the maintenance page.') ?>"><?= $t('Maintenance on') ?></a>
    <?php else: ?>
      <span class="louab-item louab-warn" title="<?= $t('The site is down for visitors: they see the maintenance page.') ?>"><?= $t('Maintenance on') ?></span>
    <?php endif ?>
  <?php endif ?>
  <?php if ($mcpOn): ?>
    <?php if ($role === 'admin'): ?>
      <a class="louab-item louab-on louab-wide" href="<?= $e($admin) ?>?r=mcp" title="<?= $t('Assistants can connect to this site. Click for MCP settings.') ?>"><?= $t('MCP on') ?></a>
    <?php else: ?>
      <span class="louab-item louab-on louab-wide" title="<?= $t('Assistants can connect to this site.') ?>"><?= $t('MCP on') ?></span>
    <?php endif ?>
  <?php endif ?>
  <span class="louab-spacer"></span>
  <details class="louab-menu">
    <summary class="louab-item"><?= $ico('<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/>') ?><span class="louab-label"><?= $e($user) ?></span></summary>
    <div class="louab-drop">
      <a href="<?= $e($admin) ?>?r=profile"><?= $t('Profile') ?></a>
      <a href="<?= $e($hideUrl) ?>" title="<?= $t('It comes back the next time you open the admin. To turn it off for good, use your Profile.') ?>"><?= $t('Hide the bar') ?></a>
    </div>
  </details>
</div>
