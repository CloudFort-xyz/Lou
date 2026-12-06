<div class="page-head">
  <h1><?= $t('Backups') ?></h1>
  <a class="btn btn-primary" href="<?= $self ?>?r=backup-new"><?= $t('Create backup') ?></a>
  <a class="btn" href="<?= $self ?>?r=backup-restore"><?= $t('Restore a backup') ?></a>
  <?php if ($files): ?><a class="btn" href="<?= $self ?>?r=backup-cleanup"><?= $t('Clean up') ?></a><?php endif ?>
</div>
<p class="muted"><?= $t('Content, images, templates and the database in one .zip. Passwords and API keys are not included.') ?></p>
<?php
$core = ['content', 'media', 'design', 'database'];
$names = static fn (array $list): string => implode(', ', array_map(static fn ($p) => $parts[$p][0], $list));
?>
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
