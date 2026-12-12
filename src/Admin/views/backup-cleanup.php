<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
$kb = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : number_format(max(1, (int) round($bytes / 1024))) . ' KB';
?>
<div class="page-head"><h1><?= $t('Clean up backups') ?></h1></div>
<p class="lead muted"><?= $t('Free up space by deleting old backups. Choose which ones, check the list, untick any you want to keep, then delete.') ?></p>

<?php if ($all === []): ?>
  <p class="muted"><?= $t('There are no backups yet. Nothing to clean up.') ?></p>
<?php else: ?>
<p><?= $t('{n} backup, {size} in all.|{n} backups, {size} in all.', ['n' => count($all), 'size' => $kb((int) array_sum(array_column($all, 'size')))]) ?>
  <?= $t('Oldest: {!old}. Newest: {!new}.', ['old' => $time(end($all)['created']), 'new' => $time($all[0]['created'])]) ?></p>

<form method="get" action="<?= $self ?>" class="stack cleanup-rule" data-cleanup-rule>
  <input type="hidden" name="r" value="backup-cleanup">
  <input type="hidden" name="before_utc" value="">
  <fieldset class="plain"><legend><?= $t('Which backups to delete') ?></legend>
  <ul class="choices">
    <li><label class="choice"><input type="radio" name="mode" value="before"<?= $mode === 'before' ? ' checked' : '' ?>>
      <span><strong><?= $t('Made before a date') ?></strong><br><small class="muted"><?= $zone !== '' ? $t('In your time zone ({zone}).', ['zone' => $zone]) : $t('In your computer’s time zone.') ?></small></span></label>
      <input type="datetime-local" name="before" value="<?= $e($beforeInput) ?>" aria-label="<?= $t('Made before') ?>" data-local-time></li>
    <li><label class="choice"><input type="radio" name="mode" value="keep"<?= $mode === 'keep' ? ' checked' : '' ?>>
      <span><strong><?= $t('All but the newest ones') ?></strong><br><small class="muted"><?= $t('How many of the newest backups to keep:') ?></small></span></label>
      <input type="number" name="keep" min="1" max="9999" step="1" value="<?= $e($keepInput) ?>" aria-label="<?= $t('Backups to keep') ?>"></li>
  </ul>
  </fieldset>
  <button class="btn" type="submit"><?= $t('Show what would be deleted') ?></button>
</form>

<?php if ($error !== ''): ?><p class="notice notice-warn" role="alert"><?= $e($error) ?></p><?php endif ?>

<?php if ($items === []): ?>
  <p class="notice notice-ok" role="status"><?= $t('No backup matches. Nothing would be deleted.') ?></p>
<?php elseif ($items !== null): ?>
<div class="media-summary widget">
  <p><strong><?= $t('{n} backup would be deleted, {size} in all.|{n} backups would be deleted, {size} in all.', ['n' => count($items), 'size' => $kb($bytes)]) ?></strong></p>
  <p class="muted"><?= $t('Deleted backups cannot be brought back. Download any you might still need first.') ?> <?= $t('{n} backup stays.|{n} backups stay.', ['n' => count($all) - count($items)]) ?></p>
</div>

<form method="post" action="<?= $self ?>?r=backup-cleanup" data-media-select>
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <table class="table list">
    <thead><tr>
      <th class="check"><input type="checkbox" data-select-all checked aria-label="<?= $t('Select all') ?>"></th>
      <th><?= $t('Created') ?></th><th><?= $t('File') ?></th><th class="num"><?= $t('Size') ?></th><th><span class="sr"><?= $t('Actions') ?></span></th>
    </tr></thead>
    <tbody>
    <?php foreach ($items as $i): ?>
      <tr>
        <td class="check"><input type="checkbox" name="file[]" value="<?= $e($i['file']) ?>" checked aria-label="<?= $t('Delete {name}', ['name' => $i['file']]) ?>"></td>
        <td><?= $time($i['created']) ?></td>
        <td><code><?= $e($i['file']) ?></code><?php if (str_starts_with($i['file'], 'before-restore-')): ?> <span class="badge badge-muted"><?= $t('before a restore') ?></span><?php endif ?></td>
        <td class="num"><?= $e($kb($i['size'])) ?></td>
        <td class="cell-actions"><a class="btn" href="<?= $self ?>?r=download&amp;file=<?= $e(rawurlencode($i['file'])) ?>"><?= $t('Download') ?></a></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <div class="media-bulk is-active" data-media-bulk>
    <span class="media-bulk-count" data-media-count></span>
    <button class="btn btn-danger" type="submit" data-confirm="<?= $t('Delete the ticked backups permanently?') ?>"><?= $t('Delete ticked backups') ?></button>
  </div>
</form>
<?php endif ?>

<details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
  <p class="muted"><?= $t('Backups are the .zip files in <code>var/backups/</code>. The time comes from the file name (UTC), or from the file’s date when the name has none. Lou already keeps only the newest 30 of the backups it names <code>lou-backup-…</code> (made before every publish and with Create backup). Backups made before a restore are never deleted on their own.') ?></p>
  <p class="muted"><?= $t('From the command line:') ?></p>
  <pre><code>php lou backup cleanup --before=2026-01-01 --yes
php lou backup cleanup --keep=10 --yes</code></pre>
  <p class="muted"><?= $t('Without <code>--yes</code> it only lists what would be deleted. Both options together delete only backups that are older than the date and not among the newest N.') ?></p>
</details>
<?php endif ?>
