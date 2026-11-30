<div class="page-head">
  <h1><?= $t('Backups') ?></h1>
  <form method="post" action="<?= $self ?>?r=backup" class="inline" id="backup-form">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="parts_chosen" value="1">
    <button class="btn btn-primary" type="submit"><?= $t('Create backup now') ?></button>
  </form>
</div>
<p class="muted"><?= $t('Content, images, templates and the database in one .zip. Passwords and API keys are not included.') ?></p>
<?php
$kb = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : number_format(max(1, (int) round($bytes / 1024))) . ' KB';
$core = ['content', 'media', 'design', 'database'];
$names = static fn (array $list): string => implode(', ', array_map(static fn ($p) => $parts[$p][0], $list));
?>
<details class="fold-small"><summary><?= $t('Choose what to include') ?></summary>
<ul class="choices">
  <?php foreach ($partSizes as $part => $bytes): ?>
  <li><label class="choice"><input type="checkbox" name="parts[]" value="<?= $e($part) ?>" form="backup-form"<?= in_array($part, $defaults, true) ? ' checked' : '' ?>>
    <span><strong><?= $e($parts[$part][0]) ?></strong> <small class="muted"><?= $e($kb($bytes)) ?></small><br><small class="muted"><?= $e($parts[$part][1]) ?></small></span></label></li>
  <?php endforeach ?>
</ul>
</details>
<?php
// Backup files end in -YYYYMMDD-HHMMSS.zip (UTC).
$madeAt = static fn (string $f): string => preg_match('/-(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})\.zip$/', $f, $m)
    ? $time("$m[1]-$m[2]-$m[3]T$m[4]:$m[5]:$m[6]Z") : '';
?>
<?php if (!$files): ?><p class="muted"><?= $t('No backups yet. One is also made automatically before every publish and restore.') ?></p><?php else: ?>
<table class="table list">
  <thead><tr><th><?= $t('Created') ?></th><th><?= $t('File') ?></th><th><?= $t('Contains') ?></th><th><?= $t('Size') ?></th><th><span class="sr"><?= $t('Actions') ?></span></th></tr></thead>
  <tbody>
  <?php foreach ($files as $f): ?>
    <tr><td><?= $madeAt($f) ?></td><td><code><?= $e($f) ?></code><?php if (str_starts_with($f, 'before-restore-')): ?> <span class="badge badge-muted"><?= $t('before a restore') ?></span><?php endif ?></td>
      <td><?php $c = $contains[$f]; if ($c === null): ?>–<?php elseif (!array_diff($core, $c)): ?><?= $t('Everything') ?><?= in_array('history', $c, true) ? $e(', ' . $parts['history'][0]) : '' ?><?php else: ?><span class="badge badge-muted"><?= $t('Partial') ?></span> <?= $e($names(array_values(array_intersect($c, [...$core, 'history'])))) ?><?php endif ?></td>
      <td><?= $e(number_format($sizes[$f] / 1024, 0)) ?> KB</td>
      <td class="cell-actions"><a class="btn" href="<?= $self ?>?r=download&amp;file=<?= $e(rawurlencode($f)) ?>"><?= $t('Download') ?></a>
        <form method="post" action="<?= $self ?>?r=backup-delete" class="inline" data-confirm="<?= $t('Delete the backup {file} permanently? Download it first if you might need it.', ['file' => $f]) ?>">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="file" value="<?= $e($f) ?>">
          <button class="btn btn-danger" type="submit"><?= $t('Delete') ?></button></form></td></tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php endif ?>
<details class="fold"><summary><h2><?= $t('Restore a backup') ?></h2> <small class="muted"><?= $t('goes to Review first') ?></small></summary>
<form method="post" action="<?= $self ?>?r=restore" enctype="multipart/form-data" class="stack" data-confirm="<?= $t('Put this backup on Review? Nothing goes live until you publish it. (The current state is backed up first.)') ?>">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <label><?= $t('Backup file') ?> <input type="file" name="backup" accept=".zip" required></label>
  <label><?= $t('Password') ?> <small class="muted"><?= $t('(only for encrypted backups)') ?></small> <input type="password" name="password" autocomplete="off"></label>
  <input type="hidden" name="parts_chosen" value="1">
  <details class="fold-small"><summary><?= $t('Choose what to restore') ?></summary>
    <small class="muted"><?= $t('Anything you untick, or that the backup doesn’t hold, stays as it is now.') ?></small>
    <ul class="choices">
      <?php foreach ($parts as $part => [$name, $about]): ?>
      <li><label class="choice"><input type="checkbox" name="parts[]" value="<?= $e($part) ?>" checked> <span><strong><?= $e($name) ?></strong><br><small class="muted"><?= $e($about) ?></small></span></label></li>
      <?php endforeach ?>
    </ul>
  </details>
  <button class="btn btn-danger" type="submit"><?= $t('Restore') ?></button>
</form>
</details>
