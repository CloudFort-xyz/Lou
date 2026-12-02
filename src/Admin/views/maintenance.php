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
<?php if (!empty($server)): ?>
  <div class="notice notice-error"><strong><?= $t('This site runs on {server}, which doesn’t read <code>.htaccess</code>.', ['server' => $server]) ?></strong>
    <?= $t('Maintenance mode only takes the site down after a developer adds a few lines to the server’s configuration once. They are under Technical details below. Without them, visitors keep seeing the site.') ?></div>
<?php endif ?>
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

  <details class="fold fold-small"<?= !empty($server) ? ' open' : '' ?>><summary><?= $t('Technical details') ?></summary>
    <p class="muted"><?= $t('Visitors and search engines get a static page with status 503 (temporarily unavailable) and a Retry-After header, so search engines keep the pages and come back later. No PHP runs for them. Assets, the admin, previews and form submissions keep working. People signed in to the admin get a cookie for this site address through the site link in the top bar, which lets them past it.') ?></p>
    <p class="muted"><?= $t('On Apache and LiteSpeed it switches a rewrite rule in the web root’s <code>.htaccess</code> (needs mod_rewrite), so it needs no publish. The end time is part of that rule. The state is kept in <code>var/maintenance.json</code>. From the command line: <code>php lou maintenance on</code> and <code>off</code>.') ?></p>
    <p class="muted"><?= $t('nginx and Caddy don’t read <code>.htaccess</code>. Add these lines to the server’s configuration once; after that the switch works without a reload. They don’t check the end time: the admin or <code>php lou maintenance</code> (for example from cron) turns it off after that time.') ?></p>
    <h4>nginx</h4>
    <div class="copy-field"><textarea class="code" id="maint-nginx" rows="8" readonly><?= $e($nginx) ?></textarea><button class="btn" type="button" data-copy="maint-nginx"><?= $t('Copy') ?></button></div>
    <h4>Caddy</h4>
    <div class="copy-field"><textarea class="code" id="maint-caddy" rows="8" readonly><?= $e($caddy) ?></textarea><button class="btn" type="button" data-copy="maint-caddy"><?= $t('Copy') ?></button></div>
  </details>
</section>
