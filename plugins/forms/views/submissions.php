<?php
/**
 * Submissions, laid out like an inbox: unread ones first catch the eye (dot + bold), one line of the message,
 * the form as a chip, and the date on the right. Filters: All / Unread, then by form.
 */
$hidden = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '"><input type="hidden" name="back" value="' . $e($back) . '">';
$q = static fn (string $f, bool $u): string => $e(($f !== '' ? '&form=' . rawurlencode($f) : '') . ($u ? '&unread=1' : ''));
$total = array_sum(array_map(static fn (array $f): int => (int) $f['n'], $forms));
$totalUnread = array_sum(array_map(static fn (array $f): int => (int) $f['unread'], $forms));
// the line shown under the sender: the message if the form has one, else the first other field
$preview = static function (array $d): string {
    $text = (string) ($d['message'] ?? '');
    if ($text === '') {
        foreach ($d as $k => $v) {
            if (!in_array($k, ['name', 'email'], true) && is_scalar($v) && trim((string) $v) !== '') {
                $text = (string) $v;
                break;
            }
        }
    }
    $text = trim((string) preg_replace('/\s+/u', ' ', $text));
    return mb_strlen($text) > 140 ? rtrim(mb_substr($text, 0, 139)) . '…' : $text;
};
?>
<div class="page-head">
  <h1><?= $t('Forms') ?></h1>
  <?php if ($total): ?><span class="muted"><?= $totalUnread ? $t('{n} unread of {total}', ['n' => $totalUnread, 'total' => $total]) : $t('All read') ?></span><?php endif ?>
  <div class="page-actions">
    <?php if ($unreadHere): ?>
    <form method="post" action="<?= $self ?>?r=submissions-read-all" class="inline">
      <?= $hidden ?>
      <input type="hidden" name="form" value="<?= $e($form) ?>">
      <button class="btn" type="submit"><?= $t('Mark all as read') ?></button>
    </form>
    <?php endif ?>
    <?php if ($total): ?><a class="btn" href="<?= $self ?>?r=export<?= $form !== '' ? '&amp;form=' . $e($form) : '' ?>"><?= $t('Download CSV') ?></a><?php endif ?>
  </div>
</div>

<?php if ($total): ?>
<div class="inbox-bar">
  <nav class="tabs" aria-label="<?= $t('Show') ?>">
    <a href="<?= $self ?>?r=submissions<?= $q($form, false) ?>"<?= !$unreadOnly ? ' aria-current="page"' : '' ?>><?= $t('All') ?></a>
    <a href="<?= $self ?>?r=submissions<?= $q($form, true) ?>"<?= $unreadOnly ? ' aria-current="page"' : '' ?>><?= $t('Unread') ?><?php if ($unreadHere): ?> <span class="tab-count"><?= (int) $unreadHere ?></span><?php endif ?></a>
  </nav>
  <?php if (count($forms) > 1): ?>
  <p class="filters">
    <span class="muted"><?= $t('Form') ?>:</span>
    <a href="<?= $self ?>?r=submissions<?= $q('', $unreadOnly) ?>"<?= $form === '' ? ' aria-current="page"' : '' ?>><?= $t('All forms') ?></a>
    <?php foreach ($forms as $f): ?>
      <a href="<?= $self ?>?r=submissions<?= $q($f['form'], $unreadOnly) ?>"<?= $form === $f['form'] ? ' aria-current="page"' : '' ?>><?= $e($f['form']) ?> <span class="muted">(<?= (int) $f['n'] ?>)</span></a>
    <?php endforeach ?>
  </p>
  <?php endif ?>
</div>
<?php endif ?>

<?php if (!$rows): ?>
<div class="empty">
  <p><strong><?= $unreadOnly ? $t('No unread submissions.') : $t('No submissions yet.') ?></strong></p>
  <p class="muted"><?= $unreadOnly ? $t('You are all caught up.') : $t('Messages sent from the forms on your site will show up here.') ?></p>
</div>
<?php else: ?>
<table class="table inbox">
  <thead><tr><th class="inbox-dot"><span class="visually-hidden"><?= $t('Unread') ?></span></th><th><?= $t('From') ?></th><th class="inbox-form"><?= $t('Form') ?></th><th class="inbox-date"><?= $t('Received') ?></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r):
      $d = json_decode($r['data'], true) ?: [];
      $isRead = $r['read_at'] !== null;
      $name = trim((string) ($d['name'] ?? ''));
      $email = trim((string) ($d['email'] ?? ''));
      $line = $preview($d);
      $href = $self . '?r=submission&amp;id=' . (int) $r['id']; ?>
    <tr<?= $isRead ? '' : ' class="unread"' ?>>
      <td class="inbox-dot"><?php if (!$isRead): ?><span class="dot" title="<?= $t('Unread') ?>"></span><span class="visually-hidden"><?= $t('Unread') ?></span><?php endif ?></td>
      <td class="inbox-main">
        <div class="inbox-who">
          <a class="inbox-name" href="<?= $href ?>"><?= $e($name !== '' ? $name : ($email !== '' ? $email : $t->plain('Submission #{id}', ['id' => $r['id']]))) ?></a>
          <?php if ($name !== '' && $email !== ''): ?><span class="inbox-email"><?= $e($email) ?></span><?php endif ?>
          <?php if ($r['status'] !== 'ok'): ?><span class="badge badge-warn" title="<?= $t('Some actions failed. Open it for details.') ?>"><?= $t($r['status']) ?></span><?php endif ?>
          <form method="post" action="<?= $self ?>?r=submission-read" class="row-actions">
            <?= $hidden ?>
            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
            <input type="hidden" name="read" value="<?= $isRead ? '0' : '1' ?>">
            <a href="<?= $href ?>"><?= $t('Open') ?></a>
            <button class="link" type="submit"><?= $isRead ? $t('Mark as unread') : $t('Mark as read') ?></button>
          </form>
        </div>
        <?php if ($line !== ''): ?><a class="inbox-preview" href="<?= $href ?>" tabindex="-1"><?= $e($line) ?></a><?php endif ?>
      </td>
      <td class="inbox-form"><span class="chip"><?= $e($r['form']) ?></span> <span class="inbox-lang"><?= $e(strtoupper((string) $r['lang'])) ?></span></td>
      <td class="inbox-date"><?= $time($r['created_at']) ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php if (count($rows) === 200): ?><p class="muted"><?= $t('Showing the latest 200. Download the CSV for all of them.') ?></p><?php endif ?>
<?php endif ?>
