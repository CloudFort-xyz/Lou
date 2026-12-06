<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
use Lou\Admin\MediaLibrary;

$file = $self . '?r=media-file&amp;src=' . rawurlencode($item['src']);
$small = $item['size'] <= 32 * 1024 * 1024;
$typeName = [
    'image' => $t->plain('Image'), 'video' => $t->plain('Video'), 'audio' => $t->plain('Audio'), 'pdf' => $t->plain('PDF'),
    'document' => $t->plain('Document'), 'archive' => $t->plain('Archive'), 'other' => $t->plain('File'),
][$item['type']];
$back = $item['theme'] ? '&amp;folder=' . rawurlencode(':theme') : ($item['folder'] !== '' ? '&amp;folder=' . rawurlencode($item['folder']) : '');
?>
<p><a href="<?= $self ?>?r=media<?= $back ?>">← <?= $t('Media') ?></a></p>
<div class="page-head">
  <h1><?= $e($item['name']) ?></h1>
  <?= $uses === [] ? '<span class="badge badge-warn">' . $t('Unused') . '</span>' : '<span class="badge badge-muted">' . $t('Used in {n} place|Used in {n} places', ['n' => count($uses)]) . '</span>' ?>
  <?php if ($item['theme']): ?><span class="chip"><?= $t('Theme image') ?></span><?php endif ?>
</div>

<div class="media-detail">
  <div class="media-preview widget">
    <?php if (!$small): ?>
      <p class="muted"><?= $t('This file is too large to preview here.') ?><?= $live ? ' <a href="' . $e($liveUrl) . '" target="_blank" rel="noopener">' . $t('Open the live file') . '</a>' : '' ?></p>
    <?php elseif ($item['type'] === 'image' && $item['ext'] !== 'svg'): ?>
      <img src="<?= $file ?>" alt=""<?= $item['width'] ? ' width="' . (int) $item['width'] . '" height="' . (int) $item['height'] . '"' : '' ?>>
    <?php elseif ($item['type'] === 'video'): ?>
      <video src="<?= $file ?>" controls preload="metadata"></video>
    <?php elseif ($item['type'] === 'audio'): ?>
      <audio src="<?= $file ?>" controls preload="metadata"></audio>
    <?php else: ?>
      <span class="media-tile media-tile-<?= $e($item['type']) ?>"><?= $e(strtoupper($item['ext'])) ?></span>
      <p><a href="<?= $file ?>" target="_blank" rel="noopener"><?= $item['type'] === 'pdf' ? $t('Open the PDF') : $t('Download') ?></a></p>
    <?php endif ?>
  </div>

  <div class="stack">
    <dl class="dl">
      <dt><?= $t('Type') ?></dt><dd><?= $e($typeName) ?> · <?= $e(strtoupper($item['ext'])) ?></dd>
      <dt><?= $t('Size') ?></dt><dd><?= $e(MediaLibrary::size($item['size'])) ?><?= $item['width'] ? ' · ' . (int) $item['width'] . ' × ' . (int) $item['height'] . ' px' : '' ?></dd>
      <dt><?= $t('Added') ?></dt><dd><?= $time($item['added']) ?></dd>
      <?php if (!$item['theme']): ?><dt><?= $t('Folder') ?></dt><dd><?= $item['folder'] !== '' ? $e($item['folder']) : $t('Not in a folder') ?></dd><?php endif ?>
      <dt><?= $t('Address') ?></dt><dd><code id="media-src"><?= $e($item['src']) ?></code> <button class="btn btn-small" type="button" data-copy="media-src"><?= $t('Copy') ?></button></dd>
    </dl>
    <?php if (!$live): ?><p class="muted"><?= $t('Not on the live site yet: it goes live when your changes are published.') ?></p><?php endif ?>
  </div>
</div>

<section class="widget settings-section stack">
  <h2><?= $t('Where it is used') ?></h2>
  <?php if ($uses === []): ?>
    <p class="muted"><?= $t('Nothing on the site uses this file at the moment.') ?></p>
  <?php else: ?>
    <ul class="media-uses">
      <?php foreach ($uses as $u): ?>
        <li><?php if ($u['href'] !== null): ?><a href="<?= $self . $e($u['href']) ?>"><?= $e($u['label']) ?></a><?php else: ?><?= $e($u['label']) ?><?php endif ?>
          <?php if ($u['kind'] === 'theme'): ?> <span class="chip"><?= $t('Theme') ?></span><?php elseif ($u['kind'] === 'settings'): ?> <span class="chip"><?= $t('Settings') ?></span><?php endif ?></li>
      <?php endforeach ?>
    </ul>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <ul><?php foreach ($uses as $u): ?><li><code><?= $e($u['path']) ?></code></li><?php endforeach ?></ul>
    </details>
  <?php endif ?>
</section>

<?php if ($item['type'] === 'image' || !$item['theme']): ?>
<section class="widget settings-section stack">
  <h2><?= $t('Replace') ?></h2>
  <p class="muted"><?= $item['type'] === 'image'
      ? $t('Upload a new image to use instead. Its address stays the same, so every page that shows this image shows the new one once it is published. It is converted to the same format.')
      : $t('Upload a new file of the same type to use instead. Its address stays the same, so every link to it gets the new file once it is published.') ?></p>
  <?php if ($uses !== []): ?><p class="notice notice-warn"><?= $t('This file is used in {n} place. All of them will change.|This file is used in {n} places. All of them will change.', ['n' => count($uses)]) ?></p><?php endif ?>
  <?php if ($item['theme']): ?><p class="muted"><?= $t('This image comes with the theme. A new theme upload may bring the designer\'s version back.') ?></p><?php endif ?>
  <form method="post" action="<?= $self ?>?r=media-replace" enctype="multipart/form-data" class="row">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="src" value="<?= $e($item['src']) ?>">
    <input type="file" name="file" accept="<?= $e($accept) ?>" required>
    <button class="btn btn-primary" type="submit"<?= $uses !== [] ? ' data-confirm="' . $t('Replace this file everywhere it is used ({n} place)?|Replace this file everywhere it is used ({n} places)?', ['n' => count($uses)]) . '"' : '' ?>><?= $t('Replace') ?></button>
  </form>
</section>
<?php endif ?>

<?php if (!$item['theme']): ?>
<section class="widget settings-section stack">
  <h2><?= $t('Organise') ?></h2>
  <form method="post" action="<?= $self ?>?r=media-move" class="row media-move">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="src[]" value="<?= $e($item['src']) ?>">
    <input type="hidden" name="back" value="item">
    <label><?= $t('Folder') ?> <select name="folder">
      <option value=""><?= $t('Not in a folder') ?></option>
      <?php foreach ($folders as $f): ?><option value="<?= $e($f) ?>"<?= $f === $item['folder'] ? ' selected' : '' ?>><?= $e($f) ?></option><?php endforeach ?>
    </select></label>
    <button class="btn" type="submit"><?= $t('Move') ?></button>
  </form>
  <?php if ($folders === []): ?><p class="muted"><?= $t('Add folders on the Media page to sort your files.') ?></p><?php endif ?>

  <form method="post" action="<?= $self ?>?r=media-delete">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="src[]" value="<?= $e($item['src']) ?>">
    <button class="btn btn-danger" type="submit" data-confirm="<?= $uses !== []
        ? $t('This file is used in {n} place. Delete it anyway? That place will show a broken image or link once this is published.|This file is used in {n} places. Delete it anyway? Those places will show a broken image or link once this is published.', ['n' => count($uses)])
        : $t('Delete this file? It disappears from the site when your changes are published.') ?>"><?= $t('Delete file') ?></button>
  </form>
</section>
<?php endif ?>
