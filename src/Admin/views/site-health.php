<?php
/**
 * Dashboard → Site health: what went wrong (Lou\Problems\ProblemLog), one plain sentence per kind of problem, what to
 * do about it, and the technical details folded away with a report to copy or send to GitHub. Then Reporting.
 *
 * @var callable $e
 * @var Lou\Admin\I18n $t
 * @var list<array<string, mixed>> $groups
 */
use Lou\Admin\CopyField;
use Lou\Admin\FoldCard;
use Lou\Problems\ProblemLog;
use Lou\Problems\Reporter;

$hidden = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '"><input type="hidden" name="show" value="' . $e($show) . '">';
$tabs = ['' => $t('All'), 'errors' => $t('Errors and warnings'), 'assistants' => $t('Assistants')];
$kindBadge = static fn (string $kind): string => match ($kind) {
    'error'     => '<span class="badge badge-err">' . $t('Error') . '</span>',
    'warning'   => '<span class="badge badge-warn">' . $t('Warning') . '</span>',
    default     => '<span class="badge badge-muted">' . $t('Assistant') . '</span>',
};
?>
<div class="page-head">
  <h1><?= $t('Site health') ?></h1>
  <?php if ($counts['']): ?><span class="muted"><?= $newCount ? $t('{n} new of {total}', ['n' => $newCount, 'total' => $counts['']]) : $t('All seen') ?></span><?php endif ?>
  <div class="page-actions">
    <?php if ($newCount): ?>
    <form method="post" action="<?= $self ?>?r=health-seen" class="inline">
      <?= $hidden ?>
      <button class="btn" type="submit"><?= $t('Mark all as seen') ?></button>
    </form>
    <?php endif ?>
    <?php if ($counts['']): ?>
    <form method="post" action="<?= $self ?>?r=health-clear" class="inline">
      <?= $hidden ?>
      <button class="btn btn-danger" type="submit" data-confirm="<?= $t('Delete every noted problem? This can’t be undone.') ?>"><?= $t('Clear the log') ?></button>
    </form>
    <?php endif ?>
  </div>
</div>
<?php require __DIR__ . '/_deprecations.php' ?>
<p class="lead"><?= $t('Lou notes here what went wrong on this site: errors, and things assistants tried but could not do. Nothing leaves this server unless you turn on reporting below.') ?></p>

<?php if ($counts['']): ?>
<div class="inbox-bar">
  <nav class="tabs" aria-label="<?= $t('Show') ?>">
    <?php foreach ($tabs as $key => $label): ?>
    <a href="<?= $self ?>?r=site-health<?= $key !== '' ? '&amp;show=' . $e($key) : '' ?>"<?= $show === $key ? ' aria-current="page"' : '' ?>><?= $label ?><?php if ($key !== '' && $counts[$key]): ?> <span class="tab-count"><?= (int) $counts[$key] ?></span><?php endif ?></a>
    <?php endforeach ?>
  </nav>
</div>
<?php endif ?>

<?php if (!$groups): ?>
<div class="empty">
  <p><strong><?= $counts[''] ? $t('Nothing of this kind.') : $t('No problems noted.') ?></strong></p>
  <p class="muted"><?= $t('When something goes wrong, or an assistant can’t do what it was asked, it shows up here.') ?></p>
</div>
<?php else: ?>
<ul class="problems">
  <?php foreach ($groups as $g):
      $vars = array_map('strval', (array) $g['vars']);
      $report = Reporter::issueText($g); ?>
  <li class="problem<?= empty($g['seen']) ? ' is-new' : '' ?>">
    <div class="problem-head">
      <?= $kindBadge((string) $g['kind']) ?>
      <?php if (empty($g['seen'])): ?><span class="badge badge-new"><?= $t('New') ?></span><?php endif ?>
      <strong class="problem-say"><?= $t(ProblemLog::SAY[$g['code']] ?? ProblemLog::SAY['php-error'], $vars) ?></strong>
      <form method="post" action="<?= $self ?>?r=health-delete" class="problem-delete">
        <?= $hidden ?>
        <input type="hidden" name="id" value="<?= $e($g['id']) ?>">
        <button class="link link-danger" type="submit" data-confirm="<?= $t('Delete this problem from the log? If it happens again, it shows up as new.') ?>"><?= $t('Delete') ?></button>
      </form>
    </div>
    <?php if (isset($vars['note'])): ?>
      <blockquote class="problem-note"><?= $e($vars['note']) ?><?php if (isset($vars['who'])): ?> <cite><?= $e($vars['who']) ?></cite><?php endif ?></blockquote>
    <?php endif ?>
    <p class="problem-msg"><?= $e($g['message']) ?></p>
    <p class="muted problem-when"><?= $t('{n} time, last {!time}|{n} times, last {!time}', ['n' => (int) $g['count'], 'time' => $time((int) $g['last'])]) ?><?php if (isset($vars['who']) && !isset($vars['note'])): ?> · <?= $e($vars['who']) ?><?php endif ?></p>
    <p class="problem-hint"><?= $t(ProblemLog::HINT[$g['code']] ?? ProblemLog::HINT['php-error']) ?></p>
    <details class="fold fold-small"><summary><?= $t('Technical details and reporting') ?></summary>
      <dl class="problem-facts">
        <dt><?= $t('Code') ?></dt><dd><code><?= $e($g['code']) ?></code></dd>
        <dt><?= $t('Where') ?></dt><dd><code><?= $e($g['source']) ?></code><?php if ($g['where'] !== ''): ?> · <code><?= $e($g['where']) ?></code><?php endif ?></dd>
        <?php if (!empty($g['tools'])): ?><dt><?= $t('Tools') ?></dt><dd><?php foreach ((array) $g['tools'] as $i => $tool): ?><?= $i ? ', ' : '' ?><code><?= $e((string) $tool) ?></code><?php endforeach ?></dd><?php endif ?>
        <dt><?= $t('First seen') ?></dt><dd><?= $time((int) $g['first']) ?></dd>
        <dt><?= $t('Lou version') ?></dt><dd><?= $e($g['version']) ?></dd>
      </dl>
      <?php if ($g['detail'] !== ''): ?><pre class="code problem-detail"><?= $e($g['detail']) ?></pre><?php endif ?>
      <p class="muted"><?= $t('This is what a report holds. Personal data, paths and keys were left out. Send it to whoever looks after the site, or, if it looks like a problem in Lou itself, report it on GitHub, where you can read it once more before sending.') ?></p>
      <?= CopyField::prose('report-' . $g['id'], $report, $t('Copy the report'), $t('Copy')) ?>
      <p><a class="btn" href="<?= $e(Reporter::issueUrl($g, $repo)) ?>" target="_blank" rel="noopener noreferrer"><?= $t('Report on GitHub') ?></a></p>
    </details>
  </li>
  <?php endforeach ?>
</ul>
<?php endif ?>

<div class="fold-cards">
<?= FoldCard::open('reporting', $t('Reporting'), $reporting['email'] !== ''
    ? $t('New problems are emailed to {email}, at most once an hour.', ['email' => $reporting['email']])
    : $t('Off. Problems stay on this page and nothing is sent anywhere.'),
    $reporting['email'] !== '' ? [$t('On'), 'ok'] : [$t('Off'), 'muted'], $reporting['saved']) ?>
  <?php if ($reporting['saved']): ?><div class="alert alert-ok"><?= $t('Reporting settings saved.') ?></div><?php endif ?>
  <p><?= $t('Get an email when something new goes wrong, for example to the developer who looks after this site. Several problems go in one email, and at most one is sent per hour.') ?></p>
  <?php if (!$mailReady): ?><div class="alert alert-error"><?= $t('Emails can’t be sent yet. Set them up on Settings → Email first.') ?> <a href="<?= $self ?>?r=email"><?= $t('Email') ?></a></div><?php endif ?>
  <form method="post" action="<?= $self ?>?r=health-reporting" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label><?= $t('Email new problems to') ?> <input type="email" name="email" value="<?= $e($reporting['email']) ?>" maxlength="200" placeholder="developer@example.com" autocomplete="off"></label>
    <label class="check"><input type="checkbox" name="assistant" value="1"<?= $reporting['assistant'] ? ' checked' : '' ?>> <?= $t('Include what assistants could not do') ?></label>
    <p class="muted"><?= $t('Leave the address empty to turn emails off.') ?><?php if ($reporting['reported_at']): ?> <?= $t('Last email: {!time}.', ['time' => $time($reporting['reported_at'])]) ?><?php endif ?></p>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save') ?></button></p>
  </form>
  <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
    <p class="muted"><?= $t('Problems are kept in <code>var/logs/</code> on this server: <code>problems.json</code> for this page and <code>error.log</code> as plain lines for SSH or FTP. <code>error.log</code> moves to <code>error.log.1</code> at 1 MB and five files are kept. Problems not seen again for 90 days are dropped. Logs are never part of backups.') ?></p>
    <p class="muted"><?= $t('Before anything is written, Lou removes email and IP addresses, tokens, keys, passwords, query strings and the server’s folder names. Form contents and tool arguments are never logged, only their names and types.') ?></p>
    <p class="muted"><?= $t('Report emails go through the site’s own email settings. They never contain the admin’s address. Nothing is ever sent to Lou’s authors: “Report on GitHub” only opens a filled-in form that you send yourself.') ?></p>
  </details>
<?= FoldCard::close() ?>
</div>
