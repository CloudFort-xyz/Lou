<?php
/** @var Lou\Content\Site $site */
$default = $site->defaultLanguage();
$langs = $site->languages();
$firstType = array_key_first($types);
$picked = $copy !== '' ? 'copy:' : (string) $firstType;
?>
<p><a href="<?= $self ?>?r=pages">← <?= $t('Pages') ?></a></p>
<h1><?= $t('Add a page') ?></h1>
<p class="lead muted"><?= $t('The new page starts hidden, so you can fill it in first. It goes on the site when you choose “Show on the site” and the change is published.') ?></p>
<form method="post" action="<?= $self ?>?r=page-new" class="stack">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <?php foreach ($langs as $l): ?>
    <label><?= count($langs) > 1 ? $t('Title ({lang})', ['lang' => strtoupper($l)]) : $t('Title') ?>
      <input name="title[<?= $e($l) ?>]" maxlength="200"<?= $l === $default ? ' required autofocus' : ' placeholder="' . $t('same as {lang} for now', ['lang' => strtoupper($default)]) . '"' ?>></label>
  <?php endforeach ?>

  <fieldset class="plain"><legend><?= $t('Start from') ?></legend>
  <ul class="choices">
    <?php foreach ($types as $id => $type): ?>
    <li><label class="choice"><input type="radio" name="from" value="<?= $e($id) ?>"<?= $picked === $id ? ' checked' : '' ?>>
      <span><strong><?= $e($type['label']) ?></strong><?php if ($type['help'] !== ''): ?><br><small class="muted"><?= $e($type['help']) ?></small><?php endif ?></span></label></li>
    <?php endforeach ?>
    <li class="copy-choice"><label class="choice"><input type="radio" name="from" value="copy:"<?= $picked === 'copy:' ? ' checked' : '' ?>>
      <span><strong><?= $t('A copy of a page') ?></strong><br><small class="muted"><?= $t('Same layout and content as the page you pick, ready to change.') ?></small></span></label>
      <label class="indent"><span class="visually-hidden"><?= $t('Page to copy') ?></span>
        <select name="copy">
          <?php foreach ($pages as $id => $label): $id = (string) $id; if ($id === 'not-found') continue; ?>
            <option value="<?= $e($id) ?>"<?= $copy === $id ? ' selected' : '' ?>><?= $e($label) ?></option>
          <?php endforeach ?>
        </select></label></li>
  </ul>
  </fieldset>

  <label><?= $t('Place it under') ?>
    <select name="parent">
      <option value=""><?= $t('As it comes (the page type’s place, or next to the copied page)') ?></option>
      <option value="-"<?= $parent === '-' ? ' selected' : '' ?>><?= $t('Top level') ?></option>
      <?php foreach ($pages as $id => $label): $id = (string) $id; if ($id === 'not-found') continue; ?>
        <option value="<?= $e($id) ?>"<?= $parent === $id ? ' selected' : '' ?>><?= $e($label) ?></option>
      <?php endforeach ?>
    </select>
    <small class="muted"><?= $t('Its address starts with the address of the page above it.') ?></small></label>

  <label class="choice"><input type="checkbox" name="menu" value="1">
    <span><?= $t('Add it to the menu') ?><br><small class="muted"><?= $t('A hidden page stays out of the menu until it is shown on the site.') ?></small></span></label>

  <details class="fold fold-small"><summary><?= $t('Web address') ?></summary>
    <p class="muted small"><?= $t('Made from the title when left empty. It can be changed until the page has been on the live site.') ?></p>
    <?php foreach ($langs as $l): ?>
      <label><?= count($langs) > 1 ? $t('Slug ({lang})', ['lang' => strtoupper($l)]) : $t('Slug') ?>
        <input name="slug[<?= $e($l) ?>]" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="<?= $t('made from the title') ?>"></label>
    <?php endforeach ?>
  </details>

  <button class="btn btn-primary" type="submit"><?= $t('Add the page') ?></button>
</form>
