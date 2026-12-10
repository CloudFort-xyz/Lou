<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var Lou\Content\Collection $collection */
$cid = $collection->id;
$live = rtrim((string) ($baseUrl ?? ''), '/');
$thumb = static fn (string $src): string => (str_starts_with($src, '/') ? $assets : '') . $src;
$langName = static fn (string $l): string => strtoupper($l);

$render = require __DIR__ . '/_field.php';
$merged = array_replace($fields, $shared['fields'] ?? []);
$title = (string) ($data['title'] ?? '');
?>
<div class="page-head">
  <h1><?= $id === '' ? $t('New: {type}', ['type' => $singular]) : $e($title !== '' ? $title : $id) ?></h1>
  <a href="<?= $self ?>?r=entries&amp;collection=<?= $e($cid) ?>&amp;lang=<?= $e($lang) ?>">← <?= $e($collectionLabel) ?></a>
  <?php if ($url !== null): ?>
    <a href="<?= $self ?>?r=edit&amp;page=<?= $e("$cid/$id") ?>&amp;lang=<?= $e($lang) ?>"><?= $t('Edit on the page') ?></a>
  <?php endif ?>
</div>
<?php require __DIR__ . '/_presence.php' ?>

<?php if ($id !== ''): $vis = $visibility; $own = in_array($ownVisibility, ['live', 'unlisted', 'hidden'], true) ? $ownVisibility : 'live'; ?>
<div class="visibility-line">
  <?php if ($vis === 'live'): ?><span class="badge"><?= $t('Live') ?></span><?php else: require __DIR__ . '/_visibility-badge.php'; endif ?>
  <?php $vid = "$cid/$id"; $back = ['back' => 'entry', 'collection' => $cid, 'page' => $id, 'lang' => $lang]; require __DIR__ . '/_visibility.php' ?>
  <span class="muted small"><?= $t('Hiding takes it off the live site but keeps it here, so it can come back with one click.') ?></span>
</div>
<?php endif ?>

<?php if (count($languages) > 1 && $id !== ''): ?>
<nav class="lang-switch" aria-label="<?= $t('Language') ?>">
  <?php foreach ($languages as $l): ?>
    <a href="<?= $self ?>?r=entry&amp;collection=<?= $e($cid) ?>&amp;id=<?= $e($id) ?>&amp;lang=<?= $e($l) ?>"<?= $l === $lang ? ' aria-current="page"' : '' ?>><?= $e($langName($l)) ?><?= in_array($l, $existing, true) ? '' : ' +' ?></a>
  <?php endforeach ?>
</nav>
<?php endif ?>

<?php if ($copiedFrom !== null): ?>
  <div class="alert"><strong><?= $t('This entry has no {lang} version yet.', ['lang' => $langName($lang)]) ?></strong> <?= $t('The form starts with the {from} text: translate it and save to add this language.', ['from' => $langName($copiedFrom)]) ?></div>
<?php endif ?>

<form method="post" action="<?= $self ?>?r=entry" enctype="multipart/form-data" class="widget settings-section stack entry-form">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="collection" value="<?= $e($cid) ?>">
  <input type="hidden" name="id" value="<?= $e($id) ?>">
  <input type="hidden" name="lang" value="<?= $e($lang) ?>">
  <?php if (count($languages) > 1 && $id === ''): ?>
    <p class="muted"><?= $t('You are writing the {lang} version. Other languages can be added after saving.', ['lang' => $langName($lang)]) ?></p>
  <?php endif ?>
  <label class="title-field"><span class="field-label"><?= $t('Title') ?> <span class="req" title="<?= $t('required') ?>">*</span></span><input name="title" value="<?= $e($title) ?>" required maxlength="200"></label>

  <?php foreach ($collection->fields->defs as $name => $def): ?>
    <?= $render($def, $name, $merged[$name] ?? null, "f[$name]", $name) ?>
  <?php endforeach ?>

  <?php foreach ($terms as $tid => $tx): $picked = $shared['terms'][$tid] ?? $data['terms'][$tid] ?? []; ?>
    <fieldset class="choices"><legend><?= $e($tx['label']) ?> <small class="muted shared-note"><?= $t('the same in every language') ?></small></legend>
      <?php foreach ($tx['terms'] as $tm): ?>
        <label class="check"><input type="checkbox" name="terms[<?= $e($tid) ?>][]" value="<?= $e($tm->id) ?>"<?= in_array($tm->id, (array) $picked, true) ? ' checked' : '' ?>> <?= $e($tm->name) ?></label>
      <?php endforeach ?>
      <?php if ($tx['terms'] === []): ?><p class="muted"><?= $t('No terms yet.') ?></p><?php endif ?>
      <a class="small" href="<?= $self ?>?r=terms&amp;taxonomy=<?= $e($tid) ?>&amp;collection=<?= $e($cid) ?>"><?= $t('Manage {name}', ['name' => $tx['label']]) ?></a>
    </fieldset>
  <?php endforeach ?>

  <details class="fold fold-small"><summary><?= $t('Web address and search engines') ?></summary>
    <div class="stack">
      <?php if ($canSlug): ?>
        <label><?= $t('Web address (slug)') ?> <input name="slug" value="<?= $e((string) ($data['slug'] ?? '')) ?>" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="<?= $t('made from the title') ?>"><?php if ($url !== null): ?><small class="muted"><?= $e($url) ?></small><?php endif ?></label>
      <?php elseif ($url !== null): ?>
        <p class="muted"><?= $t('Web address') ?>: <code><?= $e($url) ?></code></p>
      <?php endif ?>
      <label><?= $t('Search engine description') ?> <textarea name="description" rows="2" maxlength="500"><?= $e((string) ($data['description'] ?? '')) ?></textarea></label>
      <label><?= $t('Search engine title') ?> <input name="seo_title" value="<?= $e((string) ($data['seo_title'] ?? '')) ?>" maxlength="200"></label>
      <label class="check"><input type="checkbox" name="noindex" value="1"<?= !empty($data['noindex']) ? ' checked' : '' ?>> <?= $t('Hide from search engines') ?></label>
    </div>
  </details>
  <?php if (ltrim($collection->sort, '-') === 'order'): ?>
  <details class="fold fold-small"><summary><?= $t('Position in the list') ?></summary>
    <label><?= $t('Order (lower numbers come first)') ?> <input type="number" name="order" value="<?= $e((string) ($shared['order'] ?? $data['order'] ?? '')) ?>"></label>
  </details>
  <?php endif ?>

  <p class="muted"><?= $t('Saving puts the changes in your draft. Nothing changes on the live site until they are published on the Review page.') ?></p>
  <p><button class="btn btn-primary" type="submit"><?= $id === '' ? $t('Create') : $t('Save') ?></button></p>
</form>

<?php if ($id !== ''): ?>
<form method="post" action="<?= $self ?>?r=entry-delete" class="danger-zone">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="collection" value="<?= $e($cid) ?>">
  <input type="hidden" name="id" value="<?= $e($id) ?>">
  <button class="btn btn-danger" type="submit" data-confirm="<?= $t('Delete “{title}” in every language? It disappears from the site when your changes are published.', ['title' => $title]) ?>"><?= $t('Delete this entry') ?></button>
  <small class="muted">id: <code><?= $e($id) ?></code></small>
</form>
<?php endif ?>
