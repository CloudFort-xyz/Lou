<?php
/** @var Lou\Content\Page $page */
?>
<p><a href="<?= $self ?>?r=pages">← <?= $t('Pages') ?></a></p>
<h1><?= $t('Delete: {title}', ['title' => $page->title]) ?></h1>
<?php if ($blocker !== null): ?>
  <p class="notice notice-warn"><?= $e($blocker) ?></p>
  <?php if (!$page->isHidden() && !in_array($page->id, ['home', 'not-found'], true)): ?>
    <form method="post" action="<?= $self ?>?r=visibility">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($page->id) ?>"><input type="hidden" name="back" value="pages">
      <button class="btn" type="submit" name="visibility" value="hidden"><?= $t('Hide it instead') ?></button>
    </form>
  <?php endif ?>
<?php else: ?>
<p><?= $t('The page is deleted in every language. Like every change, it happens on the site when your changes are published. To take it off the site for now and keep it, hide it instead.') ?></p>
<?php if ($linkedFrom): ?>
  <div class="notice notice-warn">
    <p><?= $t('These pages link to it in their text. The links are left out once it is deleted:') ?></p>
    <ul><?php foreach ($linkedFrom as $l): ?><li><a href="<?= $self ?>?r=edit&amp;page=<?= $e($l['id']) ?>&amp;lang=<?= $e($l['lang']) ?>"><?= $e($l['title']) ?></a> (<?= $e(strtoupper($l['lang'])) ?>)</li><?php endforeach ?></ul>
  </div>
<?php endif ?>
<form method="post" action="<?= $self ?>?r=page-delete" class="stack" data-confirm="<?= $t('Delete “{title}” in every language?', ['title' => $page->title]) ?>">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="page" value="<?= $e($page->id) ?>">
  <?php if ($wasLive): ?>
  <fieldset class="plain"><legend><?= $t('Visitors who open its address') ?></legend>
  <ul class="choices">
    <li><label class="choice"><input type="radio" name="to" value="parent" checked>
      <span><strong><?= $t('Go to “{title}”', ['title' => $parent->title]) ?></strong><br><small class="muted"><?= $t('The page above it. Search engines move it over to that page.') ?></small></span></label></li>
    <li><label class="choice"><input type="radio" name="to" value="page">
      <span><strong><?= $t('Go to another page') ?></strong></span></label>
      <label class="indent"><span class="visually-hidden"><?= $t('Page to send visitors to') ?></span>
        <select name="to_page"><?php foreach ($pages as $id => $label): $id = (string) $id; ?><option value="<?= $e($id) ?>"><?= $e($label) ?></option><?php endforeach ?></select></label></li>
    <li><label class="choice"><input type="radio" name="to" value="gone">
      <span><strong><?= $t('See that it’s gone') ?></strong><br><small class="muted"><?= $t('They get the not-found page, and search engines drop the address (410 Gone).') ?></small></span></label></li>
  </ul>
  </fieldset>
  <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
    <p class="muted small"><?= $t('A permanent redirect (301), or a 410 status, is added for each language on the Redirects page. Change it there any time.') ?></p>
  </details>
  <?php else: ?>
    <p class="muted"><?= $t('It has never been on the live site, so no redirect is needed.') ?></p>
  <?php endif ?>
  <button class="btn btn-danger" type="submit"><?= $t('Delete the page') ?></button>
</form>
<?php endif ?>
