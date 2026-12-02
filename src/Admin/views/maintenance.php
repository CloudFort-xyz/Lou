<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var array{on: bool, since: int, until: ?int, by: string, messages: array<string, string>} $state */
$on = $state['on'];
$length = static fn (int $min): string => match (true) {
    $min === 0     => $t->plain('Until I turn it off'),
    $min < 60      => $t->plain('{n} minutes', ['n' => $min]),
    $min === 60    => $t->plain('1 hour'),
    $min < 1440    => $t->plain('{n} hours', ['n' => intdiv($min, 60)]),
    default        => $t->plain('1 day'),
};
?>
<div class="page-head"><h1><?= $t('Maintenance mode') ?></h1></div>

<section class="widget settings-section">
<?php if ($on): ?>
  <div class="notice notice-warn maint-state">
    <strong><?= $t('The site is down for visitors.') ?></strong>
    <?= $t('Since {!time}, turned on by {user}.', ['time' => $time($state['since']), 'user' => $state['by']]) ?>
    <?= $state['until'] ? $t('It comes back by itself at {!time}.', ['time' => $time($state['until'])]) : $t('It stays down until someone turns it off.') ?>
  </div>
  <form method="post" action="<?= $self ?>?r=maintenance" class="actions">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="off">
    <button class="btn btn-primary" type="submit"><?= $t('Turn off maintenance mode') ?></button>
    <a href="<?= $e($maintenance['siteUrl'] ?? '') ?>" target="_blank" rel="noopener"><?= $t('View the site') ?></a>
    <a href="<?= $e($showUrl) ?>" target="_blank" rel="noopener"><?= $t('See what visitors see') ?></a>
  </form>
<?php else: ?>
  <p class="muted"><?= $t('Takes the site down for visitors for a while, for example during a bigger change. They see a short message instead of the pages. You and everyone signed in to the admin can still look at the site and the previews.') ?></p>
<?php endif ?>

  <form method="post" action="<?= $self ?>?r=maintenance" class="stack"<?= $on ? '' : ' data-confirm="' . $t('Take the site down for visitors now?') . '"' ?>>
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?php if ($on): ?><h3><?= $t('Change the message or the end time') ?></h3><?php endif ?>
    <label><?= $t('How long?') ?>
      <select name="for">
        <?php if ($on): ?><option value="keep" selected><?= $t('No change') ?></option><?php endif ?>
        <?php foreach ($lengths as $min): ?><option value="<?= $min ?>"><?= $e($length($min)) ?></option><?php endforeach ?>
      </select>
    </label>
    <p class="muted"><?= $t('With a time set, the site comes back by itself.') ?></p>
    <details class="fold"<?= $on || $state['messages'] ? ' open' : '' ?>><summary><?= $t('Message for visitors') ?></summary>
      <?php foreach ($defaults as $lang => $default): ?>
        <label><?= count($defaults) > 1 ? $e(strtoupper($lang)) : $t('Message') ?>
          <textarea name="message[<?= $e($lang) ?>]" rows="3" maxlength="1000" lang="<?= $e($lang) ?>"><?= $e($state['messages'][$lang] ?? $default) ?></textarea>
        </label>
      <?php endforeach ?>
      <p class="muted"><?= $t('The page uses the site’s design. Its heading and the starting text come from the site’s texts (<code>maintenance.title</code> and <code>maintenance.text</code>).') ?></p>
    </details>
    <p><button class="btn <?= $on ? '' : 'btn-primary' ?>" type="submit"><?= $on ? $t('Save') : $t('Turn on maintenance mode') ?></button></p>
  </form>

  <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
    <p class="muted"><?= $t('Visitors and search engines get status 503 (temporarily unavailable) with a Retry-After header, so search engines keep the pages and come back later. Assets, the admin, previews and form submissions keep working. People signed in to the admin get a pass for this site address (a cookie valid for 12 hours) through the site link in the top bar.') ?></p>
    <p class="muted"><?= $t('It switches a rewrite rule in the web root’s <code>.htaccess</code> (needs mod_rewrite), so it needs no publish, and nothing runs for visitors while it is off. The state is kept in <code>var/maintenance.json</code>. From the command line: <code>php lou maintenance on</code> and <code>off</code>.') ?></p>
  </details>
</section>
