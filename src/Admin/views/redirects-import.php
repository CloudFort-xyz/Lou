<?php
/**
 * Import redirects from a CSV or .xlsx file: the upload form, then a preview of what would change.
 * Nothing is saved until "Import" on the preview. The format details sit under "Technical details".
 * @var callable $e
 */
$statusName = static fn (string $s): string => match ($s) {
    '410' => '410 Gone', '302' => '302', '307' => '307', '308' => '308', default => '',
};
$target = static function (array $r) use ($e, $statusName): string {
    if (($r['status'] ?? '') === '410') {
        return '<span class="badge badge-muted">410 Gone</span>';
    }
    $out = '<code>' . $e($r['to']) . '</code>';
    if (!empty($r['title'])) {
        $out .= ' <small class="muted">' . $e($r['title']) . '</small>';
    }
    $s = $statusName((string) ($r['status'] ?? ''));
    return $out . ($s !== '' ? ' <span class="badge badge-muted">' . $e($s) . '</span>' : '');
};
?>
<div class="page-head"><h1><?= $t('Import redirects') ?></h1></div>
<p><a href="<?= $self ?>?r=redirects">← <?= $t('Redirects') ?></a></p>

<?php if ($import === null): ?>
<section class="widget settings-section">
  <p><?= $t('Bring in redirects from a spreadsheet, for example the addresses of an earlier website. You see what would change before anything is saved.') ?></p>
  <form method="post" action="<?= $self ?>?r=redirects-import" enctype="multipart/form-data" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?= Lou\Admin\FileDrop::html($t('Spreadsheet (.xlsx or .csv)'), $t('Drop the file here, or choose it.'), $t('Choose file'), ['name' => 'file', 'accept' => '.csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'required' => true]) ?>
    <fieldset class="plain"><legend><?= $t('What to do with the current redirects') ?></legend>
      <ul class="choices">
        <li><label class="choice"><input type="radio" name="mode" value="merge" checked> <span><strong><?= $t('Add to them') ?></strong><br><small class="muted"><?= $t('New addresses are added, addresses already in the list get the file’s target, everything else stays.') ?></small></span></label></li>
        <li><label class="choice"><input type="radio" name="mode" value="replace"> <span><strong><?= $t('Replace them') ?></strong><br><small class="muted"><?= $t('The file becomes the whole list. Redirects that are not in the file are removed.') ?></small></span></label></li>
      </ul>
    </fieldset>
    <button class="btn btn-primary" type="submit"><?= $t('Check the file') ?></button>
  </form>

  <h2><?= $t('What the file looks like') ?></h2>
  <p class="muted"><?= $t('One redirect per row: the old address, the new address, and optionally a status. The first row may hold the column names.') ?></p>
  <table class="table">
    <thead><tr><th>From</th><th>To</th><th>Status</th></tr></thead>
    <tbody>
      <tr><td><code>/old-page/</code></td><td><code>/contact/</code></td><td></td></tr>
      <tr><td><code>/2019/spring-offer/</code></td><td><code>https://shop.example.com/</code></td><td>302</td></tr>
      <tr><td><code>/discontinued/</code></td><td></td><td>410</td></tr>
    </tbody>
  </table>
  <p class="muted"><?= $t('Tip: export the current list first and edit it. That file is already in the right format.') ?></p>

  <details class="tech">
    <summary><?= $t('Technical details') ?></summary>
    <ul>
      <li><?= $t('Columns: <strong>From</strong>, <strong>To</strong>, <strong>Status</strong>, found by their names in the first row (also Source/Target, Old/New, Old URL/New URL, Code). Without names, columns A, B and C are used. Other columns, like the export’s Note, are ignored.') ?></li>
      <li><?= $t('From: a path starting with /. Full addresses (https://…) are accepted and only their path is used. Addresses with a ? part cannot be redirected. Addresses match with or without the trailing slash, like the server rules.') ?></li>
      <li><?= $t('To: a path on this site, a full https:// address, or a page id (contact, or contact plus a language code like en after a vertical bar). A path or address of a page on this site is saved as that page, so the redirect keeps working if the page is renamed later.') ?></li>
      <li><?= $t('Status: empty or 301 (moved for good), 302 or 307 (temporary), 308, or 410 (gone, no To needed).') ?></li>
      <li><?= $t('CSV: UTF-8 (Excel: “CSV UTF-8”), separated by commas, semicolons or tabs. .xlsx: the first sheet is read, formatting is ignored.') ?></li>
      <li><?= $t('Limits: {rows} rows, 5 MB (this server accepts uploads up to {max}).', ['rows' => number_format($maxRows), 'max' => $maxUpload]) ?></li>
      <li><?= $t('Refused: addresses of live pages, Lou’s own folder, redirect loops, and the same address twice with different targets.') ?></li>
    </ul>
  </details>
</section>

<?php else:
    $c = $plan['counts'];
    $rows = static fn (string ...$states): array => array_values(array_filter($plan['rows'], static fn ($r) => in_array($r['state'], $states, true)));
    $conflicts = $c['change'] + $c['keep'];
?>
<section class="widget settings-section">
  <p><?= $t('<strong>{file}</strong> has {n} row.|<strong>{file}</strong> has {n} rows.', ['file' => $import['name'], 'n' => count($plan['rows'])]) ?>
    <?= $t('Nothing has changed yet.') ?></p>
  <ul class="glance">
    <li><strong><?= $c['add'] ?></strong> <?= $t('new redirects') ?></li>
    <?php if ($conflicts): ?><li><strong><?= $conflicts ?></strong> <?= $keep ? $t('already redirect elsewhere and stay as they are') : $t('already redirect elsewhere and get the file’s target') ?></li><?php endif ?>
    <?php if ($replace): ?><li><strong><?= $c['remove'] ?></strong> <?= $t('removed, because they are not in the file') ?><?php if ($c['auto_removed']): ?> <small class="muted"><?= $t('{n} of them was made automatically when a page was renamed or removed. Without it, its old address shows the not found page.|{n} of them were made automatically when pages were renamed or removed. Without them, those old addresses show the not found page.', ['n' => $c['auto_removed']]) ?></small><?php endif ?></li><?php endif ?>
    <?php if ($c['same'] + $c['duplicate']): ?><li><strong><?= $c['same'] + $c['duplicate'] ?></strong> <?= $t('already the same') ?></li><?php endif ?>
    <?php if ($c['invalid']): ?><li><strong><?= $c['invalid'] ?></strong> <?= $t('cannot be imported (see below)') ?></li><?php endif ?>
  </ul>

  <form method="get" action="<?= $self ?>" class="import-options">
    <input type="hidden" name="r" value="redirects-import">
    <input type="hidden" name="id" value="<?= $e($id) ?>">
    <fieldset class="plain"><legend><?= $t('Current redirects') ?></legend>
      <label class="check"><input type="radio" name="mode" value="merge"<?= $replace ? '' : ' checked' ?>> <?= $t('Add to them') ?></label>
      <label class="check"><input type="radio" name="mode" value="replace"<?= $replace ? ' checked' : '' ?>> <?= $t('Replace them with the file') ?></label>
    </fieldset>
    <?php if ($conflicts): ?>
    <fieldset class="plain"><legend><?= $t('Addresses that already redirect') ?></legend>
      <label class="check"><input type="radio" name="existing" value="file"<?= $keep ? '' : ' checked' ?>> <?= $t('Use the file’s target') ?></label>
      <label class="check"><input type="radio" name="existing" value="keep"<?= $keep ? ' checked' : '' ?>> <?= $t('Keep the current target') ?></label>
    </fieldset>
    <?php elseif ($keep): ?><input type="hidden" name="existing" value="keep"><?php endif ?>
    <button class="btn" type="submit"><?= $t('Update the preview') ?></button>
  </form>

  <?php if ($plan['changes'] > 0): ?>
  <form method="post" action="<?= $self ?>?r=redirects-import-apply" class="actions"<?= $c['remove'] ? ' data-confirm="' . $t('Remove {n} redirect that is not in the file?|Remove {n} redirects that are not in the file?', ['n' => $c['remove']]) . '"' : '' ?>>
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="id" value="<?= $e($id) ?>">
    <input type="hidden" name="mode" value="<?= $replace ? 'replace' : 'merge' ?>">
    <input type="hidden" name="existing" value="<?= $keep ? 'keep' : 'file' ?>">
    <input type="hidden" name="base" value="<?= $e($base) ?>">
    <button class="btn btn-primary" type="submit"><?= $t('Import {n} change|Import {n} changes', ['n' => $plan['changes']]) ?></button>
    <a href="<?= $self ?>?r=redirects-import"><?= $t('Choose another file') ?></a>
  </form>
  <p class="muted"><?= $t('Imported redirects go live with the next publish. Until then, you can undo the import on the Redirects page.') ?></p>
  <?php else: ?>
  <div class="alert"><?= $t('Nothing would change: the redirects already match the file.') ?> <a href="<?= $self ?>?r=redirects-import"><?= $t('Choose another file') ?></a></div>
  <?php endif ?>
</section>

<?php
$sections = [
    ['invalid', $t->plain('Cannot be imported'), true, $t->plain('Fix these rows in the file and upload it again, or import the rest without them.')],
    ['change', $t->plain('Get a new target'), true, null],
    ['keep', $t->plain('Already redirect elsewhere, kept as they are'), false, null],
    ['add', $t->plain('New'), $c['add'] <= 25, null],
    ['same', $t->plain('Already the same'), false, null],
    ['duplicate', $t->plain('In the file twice'), false, null],
];
foreach ($sections as [$state, $heading, $open, $hint]):
    $list = $rows($state);
    if (!$list) { continue; }
?>
<details class="fold"<?= $open ? ' open' : '' ?>>
  <summary><h2><?= $e($heading) ?> (<?= count($list) ?>)</h2></summary>
  <?php if ($hint): ?><p class="muted"><?= $e($hint) ?></p><?php endif ?>
  <table class="table list">
    <thead><tr><th><?= $t('Row') ?></th><th><?= $t('Old address') ?></th><th><?= $state === 'change' || $state === 'keep' ? $t('Now') . ' → ' . $t('In the file') : $t('New address') ?></th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): ?>
      <tr>
        <td><?= (int) $r['row'] ?></td>
        <td><code><?= $e($r['from'] !== '' ? $r['from'] : '–') ?></code></td>
        <td>
          <?php if ($state === 'invalid'): ?><?= $r['to'] !== '' ? '<code>' . $e($r['to']) . '</code>' : '' ?> <small class="text-error"><?= $e($r['message']) ?></small>
          <?php elseif ($r['old'] !== null): ?><?= $target($r['old']) ?> → <?= $target($r) ?>
          <?php else: ?><?= $target($r) ?><?php endif ?>
          <?php if ($state === 'duplicate'): ?><small class="muted"><?= $e($r['message']) ?></small><?php endif ?>
          <?php if ($r['note'] !== null && $state !== 'invalid'): ?><small class="muted"><?= $e($r['note']) ?></small><?php endif ?>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</details>
<?php endforeach ?>

<?php if ($plan['removed']): ?>
<details class="fold" open>
  <summary><h2><?= $t('Removed') ?> (<?= count($plan['removed']) ?>)</h2></summary>
  <table class="table list">
    <thead><tr><th><?= $t('Old address') ?></th><th><?= $t('Redirects to now') ?></th></tr></thead>
    <tbody>
    <?php foreach ($plan['removed'] as $r): ?>
      <tr><td><code><?= $e($r['from']) ?></code><?php if ($r['auto'] !== ''): ?> <span class="badge badge-warn"><?= $t('automatic') ?></span><?php endif ?></td><td><?= $target($r) ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table>
</details>
<?php endif ?>
<?php endif ?>
