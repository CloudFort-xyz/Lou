<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
use Lou\Admin\MediaLibrary;

$typeNames = [
    'image' => $t->plain('Images'), 'video' => $t->plain('Videos'), 'audio' => $t->plain('Audio'), 'pdf' => $t->plain('PDFs'),
    'document' => $t->plain('Documents'), 'archive' => $t->plain('Archives'), 'other' => $t->plain('Other'),
];
$current = ['type' => $type, 'folder' => $folder, 'q' => $q, 'sort' => $sort, 'view' => $view === 'list' ? 'list' : ''];
$link = static fn (array $params): string => $self . '?' . http_build_query(array_filter($params + ['r' => 'media'] + $current, fn ($v) => $v !== '' && $v !== null), '', '&amp;', PHP_QUERY_RFC3986);
$itemLink = static fn (string $src): string => $self . '?r=media-item&amp;src=' . rawurlencode($src);
$thumb = static fn (array $i): string => $self . '?r=media-file&amp;src=' . rawurlencode($i['src']);
$depth = static fn (string $f): int => substr_count($f, '/');
$leaf = static fn (string $f): string => str_contains($f, '/') ? substr($f, (int) strrpos($f, '/') + 1) : $f;
$folderName = match ($folder) {
    ''       => $t->plain('All uploads'),
    ':none'  => $t->plain('Not in a folder'),
    ':theme' => $t->plain('Theme images'),
    default  => $folder,
};
$uses = static fn (array $i): string => $i['uses'] === 0
    ? '<span class="badge badge-warn">' . $t('Unused') . '</span>'
    : '<span class="badge badge-muted">' . $t('Used in {n} place|Used in {n} places', ['n' => $i['uses']]) . '</span>';
?>
<div class="page-head">
  <h1><?= $t('Media') ?></h1>
  <span class="muted"><?= $t('{n} file|{n} files', ['n' => $uploadCount]) ?></span>
</div>

<p class="muted"><?= $t('Images and files for your pages. New uploads, replacements and deletions go to your draft, and reach the site when they are published on the Review page.') ?></p>

<form method="post" action="<?= $self ?>?r=media-upload" enctype="multipart/form-data" class="widget media-upload" data-media-upload>
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="folder" value="<?= $e($folder !== '' && $folder[0] !== ':' ? $folder : '') ?>">
  <label class="media-drop"><strong><?= $t('Add files') ?></strong> <span class="muted"><?= $t('Choose files or drop them here.') ?></span>
    <input type="file" name="files[]" multiple accept="<?= $e($accept) ?>" required></label>
  <button class="btn btn-primary" type="submit"><?= $t('Upload') ?></button>
  <?php if ($folder !== '' && $folder[0] !== ':'): ?><span class="muted"><?= $t('Into the folder {folder}', ['folder' => $folder]) ?></span><?php endif ?>
  <details class="fold fold-small"><summary><?= $t('Which files can be uploaded') ?></summary>
    <p class="muted"><?= $t('Images (JPEG, PNG, GIF, WebP) are resized and converted to WebP. Videos (MP4, WebM, OGV, MOV) up to 200 MB, and documents, audio and ZIP files up to 50 MB, are kept as they are. This server accepts uploads up to {size}.', ['size' => $maxUpload]) ?></p>
  </details>
</form>

<?php if ($unusedUploads > 0): ?>
<p class="media-cleanup-note"><a href="<?= $self ?>?r=media-cleanup"><?= $t('Clean up {n} unused file|Clean up {n} unused files', ['n' => $unusedUploads]) ?></a> <span class="muted"><?= $t('No page, entry or theme file uses them.') ?></span></p>
<?php endif ?>

<div class="media-layout">
  <nav class="media-folders" aria-label="<?= $t('Folders') ?>">
    <h2><?= $t('Folders') ?></h2>
    <ul>
      <li><a href="<?= $link(['folder' => '', 'type' => '']) ?>"<?= $folder === '' ? ' aria-current="page"' : '' ?>><?= $t('All uploads') ?> <span class="muted"><?= $uploadCount ?></span></a></li>
      <?php if ($folders): ?>
      <li><a href="<?= $link(['folder' => ':none', 'type' => '']) ?>"<?= $folder === ':none' ? ' aria-current="page"' : '' ?>><?= $t('Not in a folder') ?> <span class="muted"><?= $looseCount ?></span></a></li>
      <?php endif ?>
      <?php foreach ($folders as $f): ?>
      <li class="depth-<?= $depth($f) ?>"><a href="<?= $link(['folder' => $f, 'type' => '']) ?>"<?= $folder === $f ? ' aria-current="page"' : '' ?>><?= $e($leaf($f)) ?> <span class="muted"><?= (int) ($folderCounts[$f] ?? 0) ?></span></a></li>
      <?php endforeach ?>
      <?php if ($themeCount): ?>
      <li class="media-theme"><a href="<?= $link(['folder' => ':theme', 'type' => '']) ?>"<?= $folder === ':theme' ? ' aria-current="page"' : '' ?>><?= $t('Theme images') ?> <span class="muted"><?= $themeCount ?></span></a></li>
      <?php endif ?>
    </ul>
    <details class="fold fold-small"><summary><?= $t('New folder') ?></summary>
      <form method="post" action="<?= $self ?>?r=media-folder" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="add">
        <label><?= $t('Name') ?> <input name="name" maxlength="60" required></label>
        <?php if ($folders): ?>
        <label><?= $t('Inside') ?> <select name="parent">
          <option value=""><?= $t('(top level)') ?></option>
          <?php foreach ($folders as $f): if ($depth($f) < MediaLibrary::MAX_FOLDER_DEPTH - 1): ?><option value="<?= $e($f) ?>"<?= $f === $folder ? ' selected' : '' ?>><?= $e($f) ?></option><?php endif; endforeach ?>
        </select></label>
        <?php endif ?>
        <button class="btn" type="submit"><?= $t('Add folder') ?></button>
      </form>
    </details>
    <?php if ($folder !== '' && $folder[0] !== ':'): ?>
    <details class="fold fold-small"><summary><?= $t('Rename or remove this folder') ?></summary>
      <form method="post" action="<?= $self ?>?r=media-folder" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="folder" value="<?= $e($folder) ?>">
        <label><?= $t('New name') ?> <input name="name" maxlength="60" value="<?= $e($leaf($folder)) ?>"></label>
        <div class="row">
          <button class="btn" type="submit" name="action" value="rename"><?= $t('Rename') ?></button>
          <button class="btn btn-danger" type="submit" name="action" value="delete" data-confirm="<?= $t('Remove the folder {folder}? Its files are kept and move up a level.', ['folder' => $folder]) ?>"><?= $t('Remove folder') ?></button>
        </div>
      </form>
    </details>
    <?php endif ?>
    <p class="muted media-folders-note"><?= $t('Folders only sort this page. Moving a file never changes its address, so no page breaks.') ?></p>
  </nav>

  <div class="media-main">
    <h2 class="visually-hidden"><?= $e($folderName) ?></h2>
    <nav class="filters" aria-label="<?= $t('Type of file') ?>">
      <a href="<?= $link(['type' => '']) ?>"<?= $type === '' ? ' aria-current="page"' : '' ?>><?= $t('All') ?> (<?= $total ?>)</a>
      <?php foreach ($typeNames as $k => $name): if ($counts[$k] > 0 || $type === $k): ?>
      <a href="<?= $link(['type' => $k]) ?>"<?= $type === $k ? ' aria-current="page"' : '' ?>><?= $e($name) ?> (<?= $counts[$k] ?>)</a>
      <?php endif; endforeach ?>
      <?php if ($unused > 0 || $type === ':unused'): ?>
      <a href="<?= $link(['type' => ':unused']) ?>"<?= $type === ':unused' ? ' aria-current="page"' : '' ?>><?= $t('Unused') ?> (<?= $unused ?>)</a>
      <?php endif ?>
    </nav>

    <form method="get" action="<?= $self ?>" class="entry-filters">
      <input type="hidden" name="r" value="media">
      <?php foreach (['type' => $type, 'folder' => $folder] as $k => $v): if ($v !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= $e($v) ?>"><?php endif; endforeach ?>
      <label><?= $t('Search') ?> <input type="search" name="q" value="<?= $e($q) ?>"></label>
      <label><?= $t('Sort') ?> <select name="sort">
        <?php foreach (['new' => $t->plain('Newest first'), 'old' => $t->plain('Oldest first'), 'name' => $t->plain('Name'), 'size' => $t->plain('Largest first')] as $k => $name): ?>
        <option value="<?= $k ?>"<?= $sort === $k ? ' selected' : '' ?>><?= $e($name) ?></option>
        <?php endforeach ?>
      </select></label>
      <label><?= $t('Show as') ?> <select name="view">
        <option value=""><?= $t('Grid') ?></option>
        <option value="list"<?= $view === 'list' ? ' selected' : '' ?>><?= $t('List') ?></option>
      </select></label>
      <button class="btn" type="submit"><?= $t('Filter') ?></button>
    </form>

    <?php if ($items === []): ?>
      <div class="empty"><p><?= $total === 0 && $q === '' ? ($folder === '' ? $t('No files yet. Upload some above, or add images on a page in the editor.') : $t('This folder is empty.')) : $t('No files match.') ?></p></div>
    <?php else: ?>
    <form method="post" action="<?= $self ?>?r=media-move" id="media-bulk">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <?php if ($view === 'list'): ?>
      <table class="table list media-list">
        <thead><tr><th class="check"><span class="visually-hidden"><?= $t('Select') ?></span></th><th><?= $t('File') ?></th><th><?= $t('Type') ?></th><th><?= $t('Size') ?></th><th><?= $t('Added') ?></th><th><?= $t('Used') ?></th></tr></thead>
        <tbody>
        <?php foreach ($items as $i): ?>
          <tr>
            <td class="check"><?php if (!$i['theme']): ?><input type="checkbox" name="src[]" value="<?= $e($i['src']) ?>" aria-label="<?= $t('Select {name}', ['name' => $i['name']]) ?>"><?php endif ?></td>
            <td><a class="row-title" href="<?= $itemLink($i['src']) ?>"><?= $e($i['name']) ?></a><?php if ($i['folder'] !== '' && $folder !== $i['folder']): ?> <span class="chip"><?= $e($i['folder']) ?></span><?php endif ?></td>
            <td><?= $e(strtoupper($i['ext'])) ?><?= $i['width'] ? ' · ' . (int) $i['width'] . '×' . (int) $i['height'] : '' ?></td>
            <td><?= $e(MediaLibrary::size($i['size'])) ?></td>
            <td><?= $time($i['added'], true) ?></td>
            <td><?= $uses($i) ?></td>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
      <?php else: ?>
      <ul class="media-grid">
        <?php foreach ($items as $i): ?>
        <li class="media-card">
          <?php if (!$i['theme']): ?><input type="checkbox" name="src[]" value="<?= $e($i['src']) ?>" aria-label="<?= $t('Select {name}', ['name' => $i['name']]) ?>"><?php endif ?>
          <a href="<?= $itemLink($i['src']) ?>">
            <?php if ($i['type'] === 'image' && $i['ext'] !== 'svg' && $i['size'] <= 32 * 1024 * 1024): ?>
              <img src="<?= $thumb($i) ?>" alt="" loading="lazy" decoding="async"<?= $i['width'] ? ' width="' . (int) $i['width'] . '" height="' . (int) $i['height'] . '"' : '' ?>>
            <?php else: ?>
              <span class="media-tile media-tile-<?= $e($i['type']) ?>"><?= $e(strtoupper($i['ext'])) ?></span>
            <?php endif ?>
            <span class="media-name"><?= $e($i['name']) ?></span>
          </a>
          <span class="media-meta"><?= $e(MediaLibrary::size($i['size'])) ?> <?= $uses($i) ?></span>
        </li>
        <?php endforeach ?>
      </ul>
      <?php endif ?>
      <?php if ($folder !== ':theme'): ?>
      <div class="media-bulk row">
        <label><?= $t('Selected files:') ?> <select name="folder">
          <option value=""><?= $t('Not in a folder') ?></option>
          <?php foreach ($folders as $f): ?><option value="<?= $e($f) ?>"><?= $e($f) ?></option><?php endforeach ?>
        </select></label>
        <button class="btn" type="submit"><?= $t('Move') ?></button>
        <button class="btn btn-danger" type="submit" formaction="<?= $self ?>?r=media-delete" data-confirm="<?= $t('Delete the selected files? Pages that still use them will show a broken image or link once this is published.') ?>"><?= $t('Delete') ?></button>
      </div>
      <?php endif ?>
    </form>
    <?php endif ?>
  </div>
</div>

<details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
  <p class="muted"><?= $t('Uploads are stored in <code>site/assets/uploads/YEAR/</code> and published at <code>/assets/uploads/…</code>. Folders and upload dates are kept in <code>site/media.json</code>; files never move on disk. Theme images are the rest of <code>site/assets/</code>: they can be replaced here, but they come with the theme, so a new theme upload may bring the designer\'s version back. “Used” counts the content, settings and theme files that mention the file\'s address.') ?></p>
</details>
