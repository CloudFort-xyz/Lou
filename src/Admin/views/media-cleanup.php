<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
$m = require __DIR__ . '/_media.php';
?>
<div class="page-head"><h1><?= $t('Clean up unused files') ?></h1></div>
<p class="lead muted media-intro"><?= $t('No page, entry, site detail, setting or theme file mentions these uploads. Untick the ones you want to keep.') ?></p>

<?php if ($items === []): ?>
  <div class="empty media-empty">
    <p><strong><?= $t('Every uploaded file is in use. Nothing to clean up.') ?></strong></p>
    <p><a href="<?= $self ?>?r=media"><?= $t('Back to Media') ?></a></p>
  </div>
<?php else: ?>
<div class="media-summary widget">
  <p><strong><?= $t('{n} file, {size} in all|{n} files, {size} in all', ['n' => count($items), 'size' => $m['size']($bytes)]) ?></strong></p>
  <p class="muted"><?= $t('Deleting goes to your draft like any change: until it is published you can bring files back on the Review page, and after that under History → Changes.') ?></p>
</div>

<form method="post" action="<?= $self ?>?r=media-cleanup" data-media-select>
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <table class="table list media-list">
    <thead><tr>
      <th class="check"><input type="checkbox" data-select-all checked aria-label="<?= $t('Select all') ?>"></th>
      <th colspan="2"><?= $t('File') ?></th><th class="hide-sm"><?= $t('Type') ?></th><th class="num"><?= $t('Size') ?></th><th class="hide-sm"><?= $t('Added') ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($items as $i): ?>
      <tr>
        <td class="check"><input type="checkbox" name="src[]" value="<?= $e($i['src']) ?>" checked aria-label="<?= $t('Delete {name}', ['name' => $i['name']]) ?>"></td>
        <td class="media-list-thumb"><?= $m['thumb']($i, $self) ?></td>
        <td><a class="row-title" href="<?= $self ?>?r=media-item&amp;src=<?= $e(rawurlencode($i['src'])) ?>"><?= $e($i['name']) ?></a><?php if ($i['folder'] !== ''): ?> <span class="chip"><?= $e($i['folder']) ?></span><?php endif ?></td>
        <td class="hide-sm"><?= $e($m['type']($i)) ?></td>
        <td class="num"><?= $e($m['size']($i['size'])) ?></td>
        <td class="hide-sm"><?= $time($i['added'], true) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <div class="media-bulk is-active" data-media-bulk>
    <span class="media-bulk-count" data-media-count></span>
    <button class="btn btn-danger" type="submit" data-confirm="<?= $t('Delete the ticked files from your draft?') ?>"><?= $t('Delete ticked files') ?></button>
  </div>
</form>

<details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
  <p class="muted"><?= $t('A file counts as unused when its address (<code>/assets/uploads/…</code>) appears in no file under <code>content/</code>, <code>collections/</code>, <code>templates/</code>, in no style or script under <code>assets/</code>, and not in <code>config.php</code>, <code>menu.json</code>, <code>code.json</code> or the custom CSS. Addresses typed into custom code elsewhere, or links from other websites, are not seen. Each file is checked again just before it is deleted.') ?></p>
</details>
<?php endif ?>
