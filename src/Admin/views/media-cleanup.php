<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
use Lou\Admin\MediaLibrary;
?>
<p><a href="<?= $self ?>?r=media">← <?= $t('Media') ?></a></p>
<div class="page-head"><h1><?= $t('Clean up unused files') ?></h1></div>

<?php if ($items === []): ?>
  <div class="empty"><p><?= $t('Every uploaded file is in use. Nothing to clean up.') ?></p></div>
<?php else: ?>
<p><?= $t('No page, entry, site detail, setting or theme file mentions these uploads. Untick the ones you want to keep.') ?></p>
<p class="muted"><?= $t('Deleting goes to your draft like any change: until it is published you can bring files back on the Review page, and after that under History → Changes.') ?></p>

<form method="post" action="<?= $self ?>?r=media-cleanup">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <table class="table list media-list">
    <thead><tr><th class="check"><span class="visually-hidden"><?= $t('Delete') ?></span></th><th><?= $t('File') ?></th><th><?= $t('Size') ?></th><th><?= $t('Added') ?></th></tr></thead>
    <tbody>
    <?php foreach ($items as $i): ?>
      <tr>
        <td class="check"><input type="checkbox" name="src[]" value="<?= $e($i['src']) ?>" checked aria-label="<?= $t('Delete {name}', ['name' => $i['name']]) ?>"></td>
        <td><a href="<?= $self ?>?r=media-item&amp;src=<?= $e(rawurlencode($i['src'])) ?>"><?= $e($i['name']) ?></a><?php if ($i['folder'] !== ''): ?> <span class="chip"><?= $e($i['folder']) ?></span><?php endif ?></td>
        <td><?= $e(MediaLibrary::size($i['size'])) ?></td>
        <td><?= $time($i['added'], true) ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <div class="row">
    <button class="btn btn-danger" type="submit" data-confirm="<?= $t('Delete the ticked files from your draft?') ?>"><?= $t('Delete ticked files') ?></button>
    <span class="muted"><?= $t('{n} file, {size} in all|{n} files, {size} in all', ['n' => count($items), 'size' => MediaLibrary::size($bytes)]) ?></span>
  </div>
</form>

<details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
  <p class="muted"><?= $t('A file counts as unused when its address (<code>/assets/uploads/…</code>) appears in no file under <code>content/</code>, <code>collections/</code>, <code>templates/</code>, in no style or script under <code>assets/</code>, and not in <code>config.php</code>, <code>menu.json</code> or <code>code.json</code>. Addresses typed into custom code elsewhere, or links from other websites, are not seen. Each file is checked again just before it is deleted.') ?></p>
</details>
<?php endif ?>
