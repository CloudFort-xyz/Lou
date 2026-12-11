<?php
/** @var callable $e */
$base = rtrim((string) ($baseUrl ?? ''), '/');
?>
<h1><?= $t('Shared preview links') ?></h1>
<?php if (!$previews): ?><div class="empty"><p class="muted"><?= $t('None. Create one from the page editor to show your draft to someone.') ?></p></div><?php else: ?>
<table class="table list">
  <thead><tr><th><?= $t('Link') ?></th><th><?= $t('Kind') ?></th><th><?= $t('Expires') ?></th><th><span class="sr"><?= $t('Actions') ?></span></th></tr></thead>
  <tbody>
  <?php foreach ($previews as $token => $p): $id = 'preview-' . substr($token, 0, 8); ?>
    <tr><td><code id="<?= $e($id) ?>" class="sr"><?= $e($base . $endpoint . '/p/' . $token . '/') ?></code><code><?= $e($endpoint) ?>/p/<?= $e(substr($token, 0, 6)) ?>…</code> <small class="muted"><?= $t('by {name}', ['name' => $p['by'] ?? '?']) ?></small></td>
      <td><?= $p['kind'] === 'live' ? $t('Live viewer') : $t('Preview') ?></td>
      <td><?= $time((int) $p['expires']) ?></td>
      <td class="cell-actions"><button class="btn" type="button" data-copy="<?= $e($id) ?>"><?= $t('Copy link') ?></button>
        <form method="post" action="<?= $self ?>?r=revoke" class="inline" data-confirm="<?= $t('Revoke this link? Anyone who has it can no longer open it.') ?>">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="token" value="<?= $e($token) ?>">
        <button class="btn btn-danger" type="submit"><?= $t('Revoke') ?></button></form></td></tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php endif ?>
