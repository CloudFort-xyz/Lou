<?php $hidden = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '"><input type="hidden" name="back" value="' . $e($back) . '">'; ?>
<div class="page-head">
  <h1><?= $t('Submissions') ?></h1>
  <?php if ($unreadHere): ?>
  <form method="post" action="<?= $self ?>?r=submissions-read-all" class="inline">
    <?= $hidden ?>
    <input type="hidden" name="form" value="<?= $e($form) ?>">
    <button class="btn" type="submit"><?= $t('Mark all as read') ?></button>
  </form>
  <?php endif ?>
  <a class="btn" href="<?= $self ?>?r=export<?= $form !== '' ? '&amp;form=' . $e($form) : '' ?>"><?= $t('Download CSV') ?></a>
</div>
<?php $q = static fn (string $f, bool $u): string => $e(($f !== '' ? '&form=' . rawurlencode($f) : '') . ($u ? '&unread=1' : '')); ?>
<p class="filters">
  <a href="<?= $self ?>?r=submissions<?= $q('', $unreadOnly) ?>"<?= $form === '' ? ' aria-current="page"' : '' ?>><?= $t('All') ?></a>
  <?php foreach ($forms as $f): ?>
    <a href="<?= $self ?>?r=submissions<?= $q($f['form'], $unreadOnly) ?>"<?= $form === $f['form'] ? ' aria-current="page"' : '' ?>><?= $e($f['form']) ?> (<?= (int) $f['n'] ?>)</a>
  <?php endforeach ?>
</p>
<p class="filters">
  <a href="<?= $self ?>?r=submissions<?= $q($form, false) ?>"<?= !$unreadOnly ? ' aria-current="page"' : '' ?>><?= $t('Read and unread') ?></a>
  <a href="<?= $self ?>?r=submissions<?= $q($form, true) ?>"<?= $unreadOnly ? ' aria-current="page"' : '' ?>><?= $t('Unread only ({n})', ['n' => $unreadHere]) ?></a>
</p>
<?php if (!$rows): ?><p class="muted"><?= $unreadOnly ? $t('No unread submissions.') : $t('No submissions yet.') ?></p><?php else: ?>
<table class="table list">
  <thead><tr><th>#</th><th><?= $t('Date') ?></th><th><?= $t('Form') ?></th><th><?= $t('From') ?></th><th><?= $t('Status') ?></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): $d = json_decode($r['data'], true) ?: []; $isRead = $r['read_at'] !== null; ?>
    <tr<?= $isRead ? '' : ' class="unread"' ?>>
      <td><a href="<?= $self ?>?r=submission&amp;id=<?= (int) $r['id'] ?>"><?= (int) $r['id'] ?></a><?php if (!$isRead): ?> <span class="badge badge-new"><?= $t('New') ?></span><?php endif ?></td>
      <td><?= $time($r['created_at']) ?></td>
      <td><?= $e($r['form']) ?> <small class="muted"><?= $e($r['lang']) ?></small></td>
      <td><?= $e($d['name'] ?? '') ?> <small class="muted"><?= $e($d['email'] ?? '') ?></small>
        <form method="post" action="<?= $self ?>?r=submission-read" class="row-actions">
          <?= $hidden ?>
          <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
          <input type="hidden" name="read" value="<?= $isRead ? '0' : '1' ?>">
          <a href="<?= $self ?>?r=submission&amp;id=<?= (int) $r['id'] ?>"><?= $t('Open') ?></a>
          <button class="link" type="submit"><?= $isRead ? $t('Mark as unread') : $t('Mark as read') ?></button>
        </form>
      </td>
      <td><span class="badge<?= $r['status'] === 'ok' ? '' : ' badge-warn' ?>"><?= $t($r['status']) ?></span></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php endif ?>
