<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
use Lou\Admin\CopyField;

$m = require __DIR__ . '/_media.php';
$file = $self . '?r=media-file&amp;src=' . rawurlencode($item['src']);
$small = $item['size'] <= 32 * 1024 * 1024;
$back = $item['theme'] ? '&amp;folder=' . rawurlencode(':theme') : ($item['folder'] !== '' ? '&amp;folder=' . rawurlencode($item['folder']) : '');
$n = count($uses);
// a picture GD can crop: the Replace form gets the shape hints and crop box, and there is a Crop section (admin.js data-image-slot)
$croppable = $item['type'] === 'image' && $item['ext'] !== 'svg' && $item['width'] && $small;
$slot = $croppable ? ' data-image-slot data-current-src="' . $e($item['src']) . '" data-current-url="' . $file . '" data-current-w="' . (int) $item['width'] . '" data-current-h="' . (int) $item['height'] . '"' : '';
?>
<p class="media-back"><a href="<?= $self ?>?r=media<?= $back ?>">← <?= $item['theme'] ? $t('Theme images') : ($item['folder'] !== '' ? $e($item['folder']) : $t('Media')) ?></a></p>
<div class="page-head media-item-head">
  <h1><?= $e($item['name']) ?></h1>
  <?= $m['uses']($n) ?>
  <?php if ($item['theme']): ?><span class="chip"><?= $t('Theme image') ?></span><?php endif ?>
  <?php if (!$live): ?><span class="badge badge-warn"><?= $t('Not published yet') ?></span><?php endif ?>
</div>

<div class="media-detail">
  <div class="media-detail-main">
    <div class="media-preview<?= $item['type'] === 'image' ? ' media-preview-image' : '' ?>">
      <?php if (!$small): ?>
        <?= $m['thumb']($item, $self, 'media-preview-tile') ?>
        <p class="muted"><?= $t('This file is too large to preview here.') ?><?= $live ? ' <a href="' . $e($liveUrl) . '" target="_blank" rel="noopener">' . $t('Open the live file') . '</a>' : '' ?></p>
      <?php elseif ($item['type'] === 'image' && $item['ext'] !== 'svg'): ?>
        <img src="<?= $file ?>" alt=""<?= $item['width'] ? ' width="' . (int) $item['width'] . '" height="' . (int) $item['height'] . '"' : '' ?>>
      <?php elseif ($item['type'] === 'video'): ?>
        <video src="<?= $file ?>" controls preload="metadata"></video>
      <?php elseif ($item['type'] === 'audio'): ?>
        <?= $m['thumb']($item, $self, 'media-preview-tile') ?>
        <audio src="<?= $file ?>" controls preload="metadata"></audio>
      <?php else: ?>
        <?= $m['thumb']($item, $self, 'media-preview-tile') ?>
        <a class="btn" href="<?= $file ?>" target="_blank" rel="noopener"><?= $item['type'] === 'pdf' ? $t('Open the PDF') : $t('Download') ?></a>
      <?php endif ?>
    </div>

    <section class="widget media-uses-box">
      <h2><?= $t('Where it is used') ?></h2>
      <?php if ($uses === []): ?>
        <p class="muted"><?= $t('Nothing on the site uses this file at the moment.') ?></p>
      <?php else: ?>
        <ul class="media-uses">
          <?php foreach ($uses as $u): ?>
            <li><?php if ($u['href'] !== null): ?><a href="<?= $self . $e($u['href']) ?>"><?= $e($u['label']) ?></a><?php else: ?><span><?= $e($u['label']) ?></span><?php endif ?>
              <?php if ($u['kind'] === 'theme'): ?><span class="chip"><?= $t('Theme') ?></span><?php elseif ($u['kind'] === 'settings'): ?><span class="chip"><?= $t('Settings') ?></span><?php endif ?></li>
          <?php endforeach ?>
        </ul>
        <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
          <ul class="media-paths"><?php foreach ($uses as $u): ?><li><code><?= $e($u['path']) ?></code></li><?php endforeach ?></ul>
        </details>
      <?php endif ?>
    </section>
  </div>

  <aside class="media-detail-side">
    <section class="widget">
      <h2><?= $t('Details') ?></h2>
      <dl class="media-facts">
        <dt><?= $t('Type') ?></dt><dd><?= $e($m['type']($item)) ?> · <?= $e(strtoupper($item['ext'])) ?></dd>
        <dt><?= $t('Size') ?></dt><dd><?= $e($m['size']($item['size'])) ?></dd>
        <?php if ($item['width']): ?><dt><?= $t('Dimensions') ?></dt><dd><?= (int) $item['width'] ?> × <?= (int) $item['height'] ?> px</dd><?php endif ?>
        <dt><?= $t('Added') ?></dt><dd><?= $time($item['added']) ?></dd>
        <?php if (!$item['theme']): ?><dt><?= $t('Folder') ?></dt><dd><?= $item['folder'] !== '' ? $e($item['folder']) : '<span class="muted">' . $t('Not in a folder') . '</span>' ?></dd><?php endif ?>
      </dl>
      <div class="media-address"><span><?= $t('Address') ?></span>
        <?= CopyField::value('media-src', $item['src'], $t('Address'), $t('Copy')) ?>
      </div>
      <?php if (!$live): ?><p class="muted media-small"><?= $t('Not on the live site yet: it goes live when your changes are published.') ?></p><?php endif ?>
    </section>

    <?php if ($item['type'] === 'image' || !$item['theme']): ?>
    <section class="widget">
      <h2><?= $t('Replace') ?></h2>
      <p class="muted media-small"><?= $item['type'] === 'image'
          ? $t('Upload a new image to use instead. Its address stays the same, so every page that shows this image shows the new one once it is published. It is converted to the same format.')
          : $t('Upload a new file of the same type to use instead. Its address stays the same, so every link to it gets the new file once it is published.') ?></p>
      <?php if ($n > 0): ?><p class="notice notice-warn media-small"><?= $t('This file is used in {n} place. All of them will change.|This file is used in {n} places. All of them will change.', ['n' => $n]) ?></p><?php endif ?>
      <?php if ($item['theme']): ?><p class="muted media-small"><?= $t('This image comes with the theme. A new theme upload may bring the designer\'s version back.') ?></p><?php endif ?>
      <form method="post" action="<?= $self ?>?r=media-replace" enctype="multipart/form-data" class="media-replace"<?= $slot !== '' ? ' data-image-slot data-current-w="' . (int) $item['width'] . '" data-current-h="' . (int) $item['height'] . '"' : '' ?>>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="src" value="<?= $e($item['src']) ?>">
        <?= Lou\Admin\FileDrop::html($t('New file'), $t('Drop the file here, or choose it.'), $t('Choose file'), ['name' => 'file', 'accept' => $accept, 'required' => true]) ?>
        <?php if ($slot !== ''): ?><input type="hidden" name="crop" data-slot-crop><?php endif ?>
        <button class="btn btn-primary" type="submit"<?= $n > 0 ? ' data-confirm="' . $t('Replace this file everywhere it is used ({n} place)?|Replace this file everywhere it is used ({n} places)?', ['n' => $n]) . '"' : '' ?>><?= $t('Replace') ?></button>
      </form>
    </section>
    <?php endif ?>

    <?php if ($croppable): ?>
    <section class="widget" hidden>
      <h2><?= $t('Crop') ?></h2>
      <p class="muted media-small"><?= $t('Cut away the edges of this picture, for example to give it the shape a spot on the page needs.') ?></p>
      <form method="post" action="<?= $self ?>?r=media-crop" class="stack media-crop"<?= $slot ?> data-crop-only>
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="src" value="<?= $e($item['src']) ?>">
        <input type="hidden" name="crop" data-slot-crop>
        <div class="stack" data-slot-save hidden>
          <label class="check"><input type="radio" name="as" value="copy" checked> <?= $t('Save it as a new image (the original stays as it is)') ?></label>
          <label class="check"><input type="radio" name="as" value="replace"> <?= $n > 0
              ? $t('Replace this image, so the {n} place that uses it changes too|Replace this image, so the {n} places that use it change too', ['n' => $n])
              : $t('Replace this image') ?></label>
          <p><button class="btn btn-primary" type="submit"><?= $t('Save the crop') ?></button></p>
        </div>
      </form>
    </section>
    <?php endif ?>

    <?php if (!$item['theme']): ?>
    <section class="widget">
      <h2><?= $t('Folder') ?></h2>
      <?php if ($folders === []): ?>
        <p class="muted media-small"><?= $t('Add folders on the Media page to sort your files.') ?></p>
      <?php else: ?>
      <form method="post" action="<?= $self ?>?r=media-move" class="media-inline-form">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="src[]" value="<?= $e($item['src']) ?>">
        <input type="hidden" name="back" value="item">
        <label><span class="visually-hidden"><?= $t('Folder') ?></span><select name="folder">
          <option value=""><?= $t('Not in a folder') ?></option>
          <?php foreach ($folders as $f): ?><option value="<?= $e($f) ?>"<?= $f === $item['folder'] ? ' selected' : '' ?>><?= $e($f) ?></option><?php endforeach ?>
        </select></label>
        <button class="btn" type="submit"><?= $t('Move') ?></button>
      </form>
      <?php endif ?>
    </section>

    <form method="post" action="<?= $self ?>?r=media-delete" class="media-delete">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="src[]" value="<?= $e($item['src']) ?>">
      <button class="btn btn-danger" type="submit" data-confirm="<?= $n > 0
          ? $t('This file is used in {n} place. Delete it anyway? That place will show a broken image or link once this is published.|This file is used in {n} places. Delete it anyway? Those places will show a broken image or link once this is published.', ['n' => $n])
          : $t('Delete this file? It disappears from the site when your changes are published.') ?>"><?= $t('Delete file') ?></button>
    </form>
    <?php endif ?>
  </aside>
</div>
