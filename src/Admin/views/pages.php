<?php
/** @var callable $e */
$default = $site->defaultLanguage();
$live = rtrim((string) ($baseUrl ?? ''), '/');
?>
<div class="page-head">
  <h1><?= $t('Pages') ?></h1>
  <a class="btn btn-primary" href="<?= $self ?>?r=page-new"><?= $t('Add a page') ?></a>
  <span class="muted"><?= $t('{pages} in {languages}', ['pages' => $t->plain('{n} page|{n} pages', ['n' => count($rows)]), 'languages' => $t->plain('{n} language|{n} languages', ['n' => count($site->languages())])]) ?></span>
</div>
<?php foreach ($warnings as $w): ?><p class="notice notice-warn"><?= $e($w) ?></p><?php endforeach ?>
<table class="table list">
  <thead><tr><th><?= $t('Title') ?></th><?php foreach ($site->languages() as $l): ?><th><?= $e(strtoupper($l)) ?></th><?php endforeach ?></tr></thead>
  <tbody>
  <?php foreach ($rows as $r):
      $main = $r['translations'][$default] ?? reset($r['translations']); ?>
    <tr>
      <td>
        <?php if ($r['depth'] > 0): ?><span class="tree-dash" aria-hidden="true"><?= str_repeat('— ', $r['depth']) ?></span><?php endif ?><a class="row-title" href="<?= $self ?>?r=edit&amp;page=<?= $e($main->id) ?>&amp;lang=<?= $e($main->lang) ?>"><?= $e($main->title) ?></a>
        <?php if ($main->id === 'home'): ?><span class="badge badge-muted"><?= $t('Home page') ?></span><?php elseif ($main->isSpecial()): ?><span class="badge badge-muted"><?= $t('Not found page') ?></span><?php endif ?>
        <?php $vis = $main->visibility; $own = Lou\Content\Visibility::of($main->data); require __DIR__ . '/_visibility-badge.php' ?>
        <?php $pid = $r['id']; require __DIR__ . '/_presence-badge.php' ?>
        <div class="row-actions">
          <a href="<?= $self ?>?r=edit&amp;page=<?= $e($main->id) ?>&amp;lang=<?= $e($main->lang) ?>"><?= $t('Edit') ?></a>
          <?php if (!empty($r['schema'])): ?><a href="<?= $self ?>?r=page-fields&amp;page=<?= $e($main->id) ?>&amp;lang=<?= $e($main->lang) ?>"><?= $t('Fields') ?></a><?php endif ?>
          <?php if (!$main->isSpecial() && !$main->isHidden()): ?><a href="<?= $e($live . $site->path($main->id, $main->lang)) ?>" target="_blank" rel="noopener"><?= $t('View live') ?></a><?php endif ?>
          <?php if ($main->id !== 'home' && !$main->isSpecial()): $vid = $main->id; $back = ['back' => 'pages']; require __DIR__ . '/_visibility.php'; endif ?>
          <?php if (!$main->isSpecial()): ?><a href="<?= $self ?>?r=page-new&amp;parent=<?= $e($main->id) ?>"><?= $t('Add a subpage') ?></a><?php endif ?>
          <?php if ($main->id !== 'home' && !$main->isSpecial()): ?>
            <form class="inline" method="post" action="<?= $self ?>?r=page-duplicate"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="page" value="<?= $e($r['id']) ?>"><button class="link" type="submit"><?= $t('Duplicate') ?></button></form>
            <?php if (!empty($r['deletable'])): ?><a class="link-danger" href="<?= $self ?>?r=page-delete&amp;page=<?= $e($r['id']) ?>"><?= $t('Delete') ?></a><?php endif ?>
          <?php endif ?>
          <span class="muted">id: <code><?= $e($r['id']) ?></code></span>
        </div>
      </td>
      <?php foreach ($site->languages() as $l): ?>
        <td>
          <?php if (isset($r['translations'][$l])): $p = $r['translations'][$l]; ?>
            <a href="<?= $self ?>?r=edit&amp;page=<?= $e($p->id) ?>&amp;lang=<?= $e($l) ?>"><?= $e($p->title) ?></a>
            <small class="muted"><?= $e($site->path($p->id, $l)) ?></small>
            <?php if ($p->visibility !== $main->visibility): $vis = $p->visibility; $own = Lou\Content\Visibility::of($p->data); require __DIR__ . '/_visibility-badge.php'; endif ?>
          <?php else: ?>
            <span class="badge badge-warn"><?= $t('missing translation') ?></span>
          <?php endif ?>
        </td>
      <?php endforeach ?>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php if (!empty($collections)): ?>
<p class="muted"><?= $t('Entries of collections have their own lists:') ?>
  <?php foreach ($collections as $c): ?><a href="<?= $self ?>?r=entries&amp;collection=<?= $e($c['id']) ?>"><?= $e($c['label']) ?></a> (<?= count($c['entries']) ?>) <?php endforeach ?>
</p>
<?php endif ?>
<p class="muted"><?= $t('New pages and copies start hidden, so they can be filled in before anyone sees them. The order of the menu is set on the {!menu} page.', ['menu' => '<a href="' . $self . '?r=site-menu">' . $t('Menu') . '</a>']) ?></p>
<p class="muted"><?= $t('Hide takes a page off the live site but keeps it here, so it can be shown again with one click. Pages below it are hidden with it, and visitors who open its address are sent to the page above it. Like every change, it goes live when your changes are published.') ?></p>
