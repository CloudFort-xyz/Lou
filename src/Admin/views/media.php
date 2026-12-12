<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
use Lou\Admin\MediaLibrary;

$m = require __DIR__ . '/_media.php';
$current = ['type' => $type, 'folder' => $folder, 'q' => $q, 'sort' => $sort, 'view' => $view === 'list' ? 'list' : ''];
$link = static fn (array $params): string => $self . '?' . http_build_query(array_filter($params + ['r' => 'media'] + $current, fn ($v) => $v !== '' && $v !== null), '', '&amp;', PHP_QUERY_RFC3986);
$itemLink = static fn (string $src): string => $self . '?r=media-item&amp;src=' . rawurlencode($src);
$depth = static fn (string $f): int => substr_count($f, '/');
$leaf = static fn (string $f): string => str_contains($f, '/') ? substr($f, (int) strrpos($f, '/') + 1) : $f;
$realFolder = $folder !== '' && $folder[0] !== ':';
$folderName = match ($folder) {
    ''       => $t->plain('All uploads'),
    ':none'  => $t->plain('Not in a folder'),
    ':theme' => $t->plain('Theme images'),
    default  => $folder,
};
$canSelect = $folder !== ':theme';
?>
<div class="page-head">
  <h1><?= $t('Media') ?></h1>
  <span class="muted"><?= $t('{n} file|{n} files', ['n' => $uploadCount]) ?></span>
</div>
<p class="lead muted media-intro"><?= $t('Images and files for your pages. New uploads, replacements and deletions go to your draft, and reach the site when they are published on the Review page.') ?></p>

<form method="post" action="<?= $self ?>?r=media-upload" enctype="multipart/form-data" class="media-drop" data-media-upload>
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="folder" value="<?= $e($realFolder ? $folder : '') ?>">
  <svg class="media-drop-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v4h16v-4"/></svg>
  <div class="media-drop-text">
    <strong><?= $t('Drop files here to upload') ?></strong>
    <span class="muted"><?= $realFolder ? $t('They go into the folder {folder}.', ['folder' => $folder]) : $t('Images, PDFs, documents, videos and audio.') ?></span>
  </div>
  <label class="btn"><?= $t('Choose files') ?><input class="visually-hidden" id="media-files" type="file" name="files[]" multiple accept="<?= $e($accept) ?>" required></label>
  <button class="btn btn-primary" type="submit" data-js-hide><?= $t('Upload') ?></button>
  <span class="media-drop-status muted" role="status"></span>
  <details class="fold fold-small"><summary><?= $t('Which files can be uploaded') ?></summary>
    <p class="muted"><?= $t('Images (JPEG, PNG, GIF, WebP) are resized and converted to WebP. Videos (MP4, WebM, OGV, MOV) up to 200 MB, and documents, audio and ZIP files up to 50 MB, are kept as they are. This server accepts uploads up to {size}.', ['size' => $maxUpload]) ?></p>
  </details>
</form>

<div class="media-layout">
  <aside class="media-side">
    <details class="media-folders" open data-media-folders>
      <summary><span><?= $t('Folders') ?></span> <span class="media-folders-current muted"><?= $e($folderName) ?></span></summary>
      <ul>
        <li><a href="<?= $link(['folder' => '', 'type' => '']) ?>"<?= $folder === '' ? ' aria-current="page"' : '' ?>><span><?= $t('All uploads') ?></span> <span class="count-muted"><?= $uploadCount ?></span></a></li>
        <?php if ($folders): ?>
        <li><a href="<?= $link(['folder' => ':none', 'type' => '']) ?>"<?= $folder === ':none' ? ' aria-current="page"' : '' ?>><span><?= $t('Not in a folder') ?></span> <span class="count-muted"><?= $looseCount ?></span></a></li>
        <?php endif ?>
        <?php foreach ($folders as $f): ?>
        <li class="depth-<?= $depth($f) ?>"><a href="<?= $link(['folder' => $f, 'type' => '']) ?>"<?= $folder === $f ? ' aria-current="page"' : '' ?>><span><?= $e($leaf($f)) ?></span> <span class="count-muted"><?= (int) ($folderCounts[$f] ?? 0) ?></span></a></li>
        <?php endforeach ?>
        <?php if ($themeCount): ?>
        <li class="media-theme"><a href="<?= $link(['folder' => ':theme', 'type' => '']) ?>"<?= $folder === ':theme' ? ' aria-current="page"' : '' ?>><span><?= $t('Theme images') ?></span> <span class="count-muted"><?= $themeCount ?></span></a></li>
        <?php endif ?>
      </ul>
      <details class="fold fold-small media-new-folder">
        <summary><?= $t('New folder') ?></summary>
        <form method="post" action="<?= $self ?>?r=media-folder">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="action" value="add">
          <label><?= $t('Name') ?> <input name="name" maxlength="60" required></label>
          <?php if ($folders): ?>
          <label><?= $t('Inside') ?> <select name="parent">
            <option value=""><?= $t('(top level)') ?></option>
            <?php foreach ($folders as $f): if ($depth($f) < MediaLibrary::MAX_FOLDER_DEPTH - 1): ?><option value="<?= $e($f) ?>"<?= $f === $folder ? ' selected' : '' ?>><?= $e($f) ?></option><?php endif; endforeach ?>
          </select></label>
          <?php endif ?>
          <button class="btn btn-small" type="submit"><?= $t('Add folder') ?></button>
        </form>
      </details>
      <p class="muted media-folders-note"><?= $t('Folders only sort this page. Moving a file never changes its address, so no page breaks.') ?></p>
    </details>
  </aside>

  <section class="media-main" aria-labelledby="media-heading">
    <div class="media-head">
      <h2 id="media-heading"><?= $e($folderName) ?></h2>
      <?php if ($realFolder): ?>
      <details class="media-folder-tools">
        <summary class="btn btn-small"><?= $t('Rename or remove') ?></summary>
        <form method="post" action="<?= $self ?>?r=media-folder" class="media-popover">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="folder" value="<?= $e($folder) ?>">
          <label><?= $t('New name') ?> <input name="name" maxlength="60" value="<?= $e($leaf($folder)) ?>"></label>
          <div class="row">
            <button class="btn btn-small" type="submit" name="action" value="rename"><?= $t('Rename') ?></button>
            <button class="btn btn-small btn-danger" type="submit" name="action" value="delete" data-confirm="<?= $t('Remove the folder {folder}? Its files are kept and move up a level.', ['folder' => $folder]) ?>"><?= $t('Remove folder') ?></button>
          </div>
        </form>
      </details>
      <?php elseif ($folder === ':theme'): ?>
      <span class="muted"><?= $t('They come with the theme: you can replace them, but not move or delete them.') ?></span>
      <?php endif ?>
    </div>

    <div class="media-toolbar">
      <nav class="media-types" aria-label="<?= $t('Type of file') ?>">
        <a href="<?= $link(['type' => '']) ?>"<?= $type === '' ? ' aria-current="page"' : '' ?>><?= $t('All') ?> <span><?= $total ?></span></a>
        <?php foreach ($m['types'] as $k => $name): if ($counts[$k] > 0 || $type === $k): ?>
        <a href="<?= $link(['type' => $k]) ?>"<?= $type === $k ? ' aria-current="page"' : '' ?>><?= $e($name) ?> <span><?= $counts[$k] ?></span></a>
        <?php endif; endforeach ?>
        <?php if ($unused > 0 || $type === ':unused'): ?>
        <a class="media-type-unused" href="<?= $link(['type' => ':unused']) ?>"<?= $type === ':unused' ? ' aria-current="page"' : '' ?>><?= $t('Unused') ?> <span><?= $unused ?></span></a>
        <?php endif ?>
      </nav>
      <form method="get" action="<?= $self ?>" class="media-search" data-autosubmit>
        <input type="hidden" name="r" value="media">
        <?php foreach (['type' => $type, 'folder' => $folder, 'view' => $view === 'list' ? 'list' : ''] as $k => $v): if ($v !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= $e($v) ?>"><?php endif; endforeach ?>
        <label class="media-search-q"><span class="visually-hidden"><?= $t('Search') ?></span><input type="search" name="q" value="<?= $e($q) ?>" placeholder="<?= $t('Search by name') ?>"></label>
        <label><span class="visually-hidden"><?= $t('Sort') ?></span><select name="sort">
          <?php foreach (['new' => $t->plain('Newest first'), 'old' => $t->plain('Oldest first'), 'name' => $t->plain('Name'), 'size' => $t->plain('Largest first')] as $k => $name): ?>
          <option value="<?= $k ?>"<?= $sort === $k ? ' selected' : '' ?>><?= $e($name) ?></option>
          <?php endforeach ?>
        </select></label>
        <button class="btn" type="submit" data-js-hide><?= $t('Filter') ?></button>
        <span class="media-views" role="group" aria-label="<?= $t('Show as') ?>">
          <a href="<?= $link(['view' => '']) ?>"<?= $view !== 'list' ? ' aria-current="page"' : '' ?> title="<?= $t('Grid') ?>"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="4" y="4" width="7" height="7"/><rect x="13" y="4" width="7" height="7"/><rect x="4" y="13" width="7" height="7"/><rect x="13" y="13" width="7" height="7"/></svg><span class="visually-hidden"><?= $t('Grid') ?></span></a>
          <a href="<?= $link(['view' => 'list']) ?>"<?= $view === 'list' ? ' aria-current="page"' : '' ?> title="<?= $t('List') ?>"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 6h11M9 12h11M9 18h11"/><path d="M4 6h1M4 12h1M4 18h1"/></svg><span class="visually-hidden"><?= $t('List') ?></span></a>
        </span>
      </form>
    </div>

    <?php if ($unusedUploads > 0 && $type !== ':unused'): ?>
    <p class="media-hint"><?= $t('{n} uploaded file is not used anywhere.|{n} uploaded files are not used anywhere.', ['n' => $unusedUploads]) ?> <a href="<?= $self ?>?r=media-cleanup"><?= $t('Clean up unused files') ?></a></p>
    <?php endif ?>

    <?php if ($items === []): ?>
      <div class="empty media-empty">
        <p><strong><?= $total === 0 && $q === '' ? ($folder === '' ? $t('No files yet') : $t('This folder is empty.')) : $t('No files match.') ?></strong></p>
        <?php if ($total === 0 && $q === '' && $folder !== ':theme'): ?><p class="muted"><?= $t('Drop files on the box above, or add images on a page in the editor.') ?></p><?php endif ?>
      </div>
    <?php else: ?>
    <form method="post" action="<?= $self ?>?r=media-move" id="media-bulk" data-media-select>
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <?php if ($view === 'list'): ?>
      <table class="table list media-list">
        <thead><tr>
          <th class="check"><?php if ($canSelect): ?><input type="checkbox" data-select-all aria-label="<?= $t('Select all') ?>"><?php endif ?></th>
          <th colspan="2"><?= $t('File') ?></th><th class="hide-sm"><?= $t('Type') ?></th><th class="num"><?= $t('Size') ?></th><th class="hide-sm"><?= $t('Added') ?></th><th><?= $t('Used') ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($items as $i): ?>
          <tr>
            <td class="check"><?php if (!$i['theme']): ?><input type="checkbox" name="src[]" value="<?= $e($i['src']) ?>" aria-label="<?= $t('Select {name}', ['name' => $i['name']]) ?>"><?php endif ?></td>
            <td class="media-list-thumb"><a href="<?= $itemLink($i['src']) ?>" tabindex="-1" aria-hidden="true"><?= $m['thumb']($i, $self) ?></a></td>
            <td><a class="row-title" href="<?= $itemLink($i['src']) ?>"><?= $e($i['name']) ?></a><?php if ($i['folder'] !== '' && $folder !== $i['folder']): ?> <span class="chip"><?= $e($i['folder']) ?></span><?php endif ?></td>
            <td class="hide-sm"><?= $e($m['type']($i)) ?> <span class="muted">· <?= $e(strtoupper($i['ext'])) ?><?= $i['width'] ? ' · ' . (int) $i['width'] . '×' . (int) $i['height'] : '' ?></span></td>
            <td class="num"><?= $e($m['size']($i['size'])) ?></td>
            <td class="hide-sm"><?= $time($i['added'], true) ?></td>
            <td><?= $m['uses']($i['uses']) ?></td>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
      <?php else: ?>
      <ul class="media-grid">
        <?php foreach ($items as $i): ?>
        <li class="media-card">
          <a class="media-card-link" href="<?= $itemLink($i['src']) ?>" title="<?= $e($i['name']) ?>">
            <span class="media-card-thumb"><?= $m['thumb']($i, $self) ?></span>
            <span class="media-name"><?= $e($i['name']) ?></span>
          </a>
          <span class="media-meta"><span><?= $e($m['size']($i['size'])) ?></span> <?= $m['uses']($i['uses']) ?></span>
          <?php if (!$i['theme']): ?><input class="media-check" type="checkbox" name="src[]" value="<?= $e($i['src']) ?>" aria-label="<?= $t('Select {name}', ['name' => $i['name']]) ?>"><?php endif ?>
        </li>
        <?php endforeach ?>
      </ul>
      <?php endif ?>
      <?php if ($canSelect): ?>
      <div class="media-bulk" data-media-bulk>
        <span class="media-bulk-count" data-media-count><?= $t('Selected files:') ?></span>
        <label class="media-bulk-move"><span><?= $t('Move to') ?></span><select name="folder">
          <option value=""><?= $t('Not in a folder') ?></option>
          <?php foreach ($folders as $f): ?><option value="<?= $e($f) ?>"><?= $e($f) ?></option><?php endforeach ?>
        </select></label>
        <button class="btn btn-small" type="submit"><?= $t('Move') ?></button>
        <button class="btn btn-small btn-danger" type="submit" formaction="<?= $self ?>?r=media-delete" data-confirm="<?= $t('Delete the selected files? Pages that still use them will show a broken image or link once this is published.') ?>"><?= $t('Delete') ?></button>
        <button class="btn btn-small btn-link" type="button" data-select-none hidden><?= $t('Clear selection') ?></button>
      </div>
      <?php endif ?>
    </form>
    <?php endif ?>
  </section>
</div>

<details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
  <p class="muted"><?= $t('Uploads are stored in <code>site/assets/uploads/YEAR/</code> and published at <code>/assets/uploads/…</code>. Folders and upload dates are kept in <code>site/media.json</code>; files never move on disk. Theme images are the rest of <code>site/assets/</code>: they can be replaced here, but they come with the theme, so a new theme upload may bring the designer\'s version back. “Used” counts the content, settings and theme files that mention the file\'s address.') ?></p>
</details>
