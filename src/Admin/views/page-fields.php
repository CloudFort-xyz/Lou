<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var Lou\Content\Fields $schema */
$thumb = static fn (string $src): string => (str_starts_with($src, '/') ? $assets : '') . $src;
$render = require __DIR__ . '/_field.php';
?>
<div class="page-head">
  <h1><?= $e($pageTitle) ?></h1>
  <a href="<?= $self ?>?r=edit&amp;page=<?= $e($pageId) ?>&amp;lang=<?= $e($lang) ?>"><?= $t('Edit on the page') ?></a>
  <a href="<?= $self ?>?r=pages"><?= $t('All pages') ?></a>
</div>
<?php require __DIR__ . '/_presence.php' ?>

<?php if (count($languages) > 1): ?>
<nav class="lang-switch" aria-label="<?= $t('Language') ?>">
  <?php foreach ($languages as $l): ?>
    <a href="<?= $self ?>?r=page-fields&amp;page=<?= $e($pageId) ?>&amp;lang=<?= $e($l) ?>"<?= $l === $lang ? ' aria-current="page"' : '' ?>><?= $e(strtoupper($l)) ?></a>
  <?php endforeach ?>
</nav>
<?php endif ?>

<form method="post" action="<?= $self ?>?r=page-fields" enctype="multipart/form-data" class="widget settings-section stack entry-form">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="page" value="<?= $e($pageId) ?>">
  <input type="hidden" name="lang" value="<?= $e($lang) ?>">
  <p class="muted"><?= $t('Every field of this page in one place, including the ones that have no visible spot on the page.') ?></p>
  <?php foreach ($schema->defs as $name => $def): ?>
    <?= $render($def, $name, $fields[$name] ?? null, "f[$name]", $name) ?>
  <?php endforeach ?>
  <p class="muted"><?= $t('Saving puts the changes in your draft. Nothing changes on the live site until they are published on the Review page.') ?></p>
  <p><button class="btn btn-primary" type="submit"><?= $t('Save') ?></button></p>
  <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
    <p class="muted"><?= $t('The fields come from {!file}. Your assistant can add or change them.', ['file' => '<code>site/fields/' . $e($template) . '.json</code>']) ?></p>
  </details>
</form>
