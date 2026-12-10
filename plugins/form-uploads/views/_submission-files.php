<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
use Lou\Plugin\FormUploads\Names;
?>
<h2><?= $t('Files') ?></h2>
<table class="table list">
  <tbody>
  <?php foreach ($files as $f): ?>
    <tr>
      <td class="media-list-thumb"><?php if ($f['present'] && $f['width'] !== null): ?><img class="media-thumb" src="<?= $self ?>?r=form-file&amp;id=<?= (int) $f['id'] ?>&amp;inline=1" alt="" loading="lazy"><?php endif ?></td>
      <td><strong><?= $e($f['name']) ?></strong><br><small class="muted"><?= $e(Names::size((int) $f['bytes'])) ?> · <?= $e($f['field']) ?></small></td>
      <td class="cell-actions">
      <?php if ($f['present']): ?>
        <a class="btn" href="<?= $self ?>?r=form-file&amp;id=<?= (int) $f['id'] ?>"><?= $t('Download') ?></a>
      <?php elseif ($f['deleted_at'] !== null): ?>
        <small class="muted"><?= $t('Deleted {!when}, after the {n} days files are kept.', ['when' => $time($f['deleted_at']), 'n' => $keepDays]) ?></small>
      <?php else: ?>
        <small class="muted"><?= $t('The file is missing on the server. The host’s malware scanner may have removed it.') ?></small>
      <?php endif ?>
      </td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<p class="muted"><small><?= $t('Files come from visitors. Lou checks them and re-encodes images, but open documents only from senders you expect.') ?></small></p>
<details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
  <ul>
  <?php foreach ($files as $f): ?>
    <li><code><?= $e($f['name']) ?></code>: <?= $e(strtoupper((string) $f['ext'])) ?><?= $f['width'] !== null ? ', ' . (int) $f['width'] . '×' . (int) $f['height'] . ' px' : '' ?>, SHA-256 <code><?= $e($f['sha256']) ?></code></li>
  <?php endforeach ?>
  </ul>
  <p class="muted"><?= $t('Kept in <code>var/plugins/form-uploads/</code> outside the website under random names. Downloads are recorded in the audit log.') ?></p>
</details>
