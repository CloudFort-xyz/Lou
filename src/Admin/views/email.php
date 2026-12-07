<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
use Lou\Admin\FoldCard;

$sel = static fn (string $a, string $b): string => $a === $b ? ' selected' : '';
$notSending = $mail['transport'] === 'log' || $smtp['host'] === '';
$sender = $mail['from_name'] !== '' ? $e($mail['from_name']) . ' &lt;' . $e($mail['from']) . '&gt;' : $e($mail['from']);
?>
<div class="page-head"><h1><?= $t('Email') ?></h1><?php require __DIR__ . '/_fold-all.php' ?></div>

<div class="fold-cards">
<?= FoldCard::open('email', $t('Sending'), match (true) {
    $mail['transport'] === 'log' => $t('Form emails only go to <code>var/mail.log</code>.'),
    $smtp['host'] === ''         => $t('No SMTP server is set.'),
    default                      => $t('From {!sender} through {server}', ['sender' => $sender, 'server' => $smtp['host'] . ':' . $smtp['port']]),
}, $notSending ? [$t('Not sending'), 'err'] : [$t('On'), 'ok'], $notSending || $mailSaved) ?>
  <?php if ($mailSaved): ?><div class="alert alert-ok"><?= $t('Email settings saved. Send a test email below to check them.') ?></div><?php endif ?>
  <?php if ($mail['transport'] === 'log'): ?>
    <div class="alert alert-error"><strong><?= $t('Emails are not being sent.') ?></strong> <?= $t('Form emails only go to <code>var/mail.log</code>. Choose “Send with SMTP” to deliver them.') ?></div>
  <?php elseif ($smtp['host'] === ''): ?>
    <div class="alert alert-error"><strong><?= $t('No SMTP server is set.') ?></strong> <?= $t('Form emails cannot be delivered until it is.') ?></div>
  <?php endif ?>
  <form method="post" action="<?= $self ?>?r=mail-settings" class="stack" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label><?= $t('Sending') ?>
      <select name="transport" id="mail-transport">
        <option value="smtp"<?= $sel($mail['transport'], 'smtp') ?>><?= $t('Send with SMTP') ?></option>
        <option value="log"<?= $sel($mail['transport'], 'log') ?>><?= $t('Don’t send, write to a log file (for testing)') ?></option>
      </select>
    </label>
    <div class="cols">
      <label><?= $t('Sender address') ?> <input type="email" name="from" id="mail-from" value="<?= $e($mail['from']) ?>"<?= $mail['transport'] === 'log' ? '' : ' required' ?> maxlength="200" placeholder="web@example.hu"></label>
      <label><?= $t('Sender name') ?> <input name="from_name" value="<?= $e($mail['from_name']) ?>" maxlength="100" placeholder="<?= $e($siteName) ?>"></label>
    </div>
    <p class="muted"><?= $t('Use an address on your own domain that the SMTP account is allowed to send from, or mail may land in spam. Visitors\' addresses are set as Reply-To.') ?></p>

    <details class="fold"<?= $smtp['host'] === '' || $mail['transport'] === 'log' ? ' open' : '' ?>><summary><h3><?= $t('SMTP server') ?></h3><?php if ($smtp['host'] !== ''): ?> <small class="muted"><?= $e($smtp['host']) ?>:<?= (int) $smtp['port'] ?></small><?php endif ?></summary>
    <?php if ($smtpSource === 'env'): ?><p class="muted"><?= $t('Currently read from <code>.env.php</code>. Saving here stores the values in the admin instead, and they take over.') ?></p><?php endif ?>
    <div class="cols">
      <label><?= $t('Server') ?> <input name="host" value="<?= $e($smtp['host']) ?>" maxlength="253" placeholder="mail.example.hu" autocapitalize="off" spellcheck="false"></label>
      <label><?= $t('Encryption') ?>
        <select name="secure" id="smtp-secure">
          <option value="tls"<?= $sel($smtp['secure'], 'tls') ?>><?= $t('STARTTLS (usually port 587)') ?></option>
          <option value="ssl"<?= $sel($smtp['secure'], 'ssl') ?>><?= $t('SSL/TLS (usually port 465)') ?></option>
          <option value=""<?= $sel($smtp['secure'], '') ?>><?= $t('None (not recommended)') ?></option>
        </select>
      </label>
      <label><?= $t('Port') ?> <input type="number" name="port" id="smtp-port" value="<?= (int) $smtp['port'] ?>" min="1" max="65535" required></label>
    </div>
    <div class="cols">
      <label><?= $t('User name') ?> <input name="user" value="<?= $e($smtp['user']) ?>" maxlength="200" autocomplete="off" autocapitalize="off" spellcheck="false"></label>
      <label><?= $t('Password') ?>
        <input type="password" name="pass" maxlength="500" autocomplete="new-password" placeholder="<?= $smtp['hasPass'] ? $t('Saved. Leave empty to keep it') : '' ?>">
      </label>
    </div>
    <?php if ($smtp['hasPass']): ?><label class="check"><input type="checkbox" name="clear_pass" value="1"> <?= $t('Remove the saved password') ?></label><?php endif ?>
    <p class="muted"><?= $t('The password is never shown again and is not included in backups.') ?></p>
    <details class="fold fold-small"><summary><?= $t('Where is it stored?') ?></summary>
      <p class="muted"><?= $t('Outside the web root in <code>var/secrets.json</code>, readable only by the site\'s own user (mode 0600).') ?></p>
    </details>
    </details>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save email settings') ?></button></p>
  </form>
<?= FoldCard::close() ?>

<?= FoldCard::open('mail-test', $t('Send a test email'), $t('Check that the saved settings deliver.'), null, (bool) $testResult) ?>
  <?php if ($testResult): ?><div class="alert <?= $testResult['ok'] ? 'alert-ok' : 'alert-error' ?>"><?= $testResult['ok'] ? '' : '<strong>' . $t('The test email failed.') . '</strong> ' ?><?= $e($testResult['message']) ?></div><?php endif ?>
  <form method="post" action="<?= $self ?>?r=mail-test#mail-test" class="field-row field-row-short">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="email" name="to" value="<?= $e($testTo ?? '') ?>" required placeholder="you@example.hu" aria-label="<?= $t('Send the test email to') ?>">
    <button class="btn" type="submit"><?= $t('Send test email') ?></button>
  </form>
  <p class="muted"><?= $t('Uses the saved settings, so save your changes first.') ?></p>
<?= FoldCard::close() ?>
</div>
