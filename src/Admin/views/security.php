<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
use Lou\Build\CustomCode;

$options = [
    CustomCode::CSP_STRICT => [$t('Strict (recommended)'), $t('Only the site itself, the form captcha and what the custom code needs may load scripts, styles, frames and connections. This blocks most injected or unexpected code.')],
    CustomCode::CSP_REPORT => [$t('Report only (for testing)'), $t('Nothing is blocked, but browsers list in their developer console everything the strict policy would block. Useful to find which addresses a tool needs, then switch back to strict.')],
    CustomCode::CSP_OFF    => [$t('Off'), $t('No policy is sent. Any script the site loads can load anything else. Use this only if a tool can\'t work with the policy at all.')],
];
?>
<div class="page-head"><h1><?= $t('Security') ?></h1></div>

<section class="widget settings-section" id="admin-address">
  <h2><?= $t('Admin address') ?></h2>
  <?php if ($adminSlug !== null): ?>
    <p><?= $t('The admin has a secret address. Only people who know it can reach the login page; every other address shows the site’s “page not found” page.') ?></p>
    <div class="copy-field">
      <input class="code" id="admin-url" readonly value="<?= $e($adminUrl) ?>" aria-label="<?= $t('Admin address') ?>" data-select>
      <button class="btn btn-primary" type="button" data-copy="admin-url"><?= $t('Copy') ?></button>
    </div>
    <p class="muted"><?= $t('Bookmark it, and share it only with the people who use the admin. Invites and password links already point to it.') ?></p>
  <?php else: ?>
    <div class="alert"><strong><?= $t('The admin is at an address anyone can guess.') ?></strong> <?= $t('Anyone can open the login page and try passwords. A secret address hides it.') ?></div>
    <div class="copy-field">
      <input class="code" id="admin-url" readonly value="<?= $e($adminUrl) ?>" aria-label="<?= $t('Admin address') ?>" data-select>
    </div>
  <?php endif ?>

  <?php if ($adminFromEnv): ?>
    <p class="muted"><?= $t('This address is set in <code>.env.php</code> on the server, so it can only be changed there.') ?></p>
  <?php else: ?>
    <form method="post" action="<?= $self ?>?r=admin-url" class="actions">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="action" value="new">
      <?php if ($adminSlug !== null): ?>
        <button class="btn" type="submit" data-confirm="<?= $t('The current address stops working at once, for everyone. Make a new one?') ?>"><?= $t('Make a new secret address') ?></button>
      <?php else: ?>
        <button class="btn btn-primary" type="submit" data-confirm="<?= $t('The admin moves to a new secret address straight away, and the old address stops working. You are taken there, so you can bookmark it. Continue?') ?>"><?= $t('Use a secret address') ?></button>
      <?php endif ?>
    </form>
  <?php endif ?>

  <details class="fold fold-small"><summary><?= $t('Choose the address yourself, turn it off, or recover a lost one') ?></summary>
    <?php if (!$adminFromEnv): ?>
      <form method="post" action="<?= $self ?>?r=admin-url" class="stack">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="custom">
        <label><?= $t('Your own secret part of the address') ?>
          <span class="input-prefix"><span class="muted"><?= $e($endpointUrl) ?></span><input name="admin_slug" class="code" value="<?= $e($adminSlug ?? '') ?>" minlength="12" maxlength="64" pattern="[a-z0-9][a-z0-9_\-]{11,63}" required autocomplete="off" spellcheck="false"></span></label>
        <p class="muted"><?= $t('12 to 64 lowercase letters, digits, _ or -. Make it long and hard to guess, not a word or a name.') ?></p>
        <p><button class="btn" type="submit" data-confirm="<?= $t('The current address stops working at once, for everyone. Continue?') ?>"><?= $t('Save this address') ?></button></p>
      </form>
      <?php if ($adminSlug !== null): ?>
        <form method="post" action="<?= $self ?>?r=admin-url" class="stack">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="action" value="off">
          <p class="muted"><?= $t('Without a secret address the admin is at {url}. Only turn it off if the server can’t serve the secret address (it needs Apache’s or LiteSpeed’s rewrite module).', ['url' => $oldAdminUrl]) ?></p>
          <p><button class="btn" type="submit" data-confirm="<?= $t('Anyone will be able to find the login page again. Turn the secret address off?') ?>"><?= $t('Turn the secret address off') ?></button></p>
        </form>
      <?php endif ?>
    <?php endif ?>
    <p class="muted"><?= $t('Lost the address? Someone with access to the server’s files (FTP or the hosting panel’s file manager) can find it as <code>admin_slug</code> in <code>var/settings.json</code>, or run <code>php lou admin-url</code>. To set or replace it there, add <code>\'admin_slug\' => \'your-secret-address\'</code> to <code>.env.php</code>; <code>\'admin_slug\' => false</code> brings back the old address. <code>.env.php</code> wins over this page.') ?></p>
    <p class="muted"><?= $t('AI assistants are not affected: the MCP address and their sign-in stay the same, and their sign-in page never shows the admin’s address. Changing the address needs no rebuild.') ?></p>
  </details>
</section>

<section class="widget settings-section" id="csp">
  <h2><?= $t('Security policy for the live site') ?></h2>
  <?php if ($cspMode === CustomCode::CSP_OFF): ?>
    <div class="alert alert-error"><strong><?= $t('The security policy is off.') ?></strong> <?= $t('Visitors\' browsers don\'t block anything the site did not mean to load.') ?></div>
  <?php elseif ($cspMode === CustomCode::CSP_REPORT): ?>
    <div class="alert"><strong><?= $t('The security policy only reports.') ?></strong> <?= $t('Nothing is blocked until it is set back to strict.') ?></div>
  <?php endif ?>
  <p class="muted"><?= $t('Browsers use this policy to decide what the site\'s pages may load and run. The strict policy stops most attacks that slip code into a page, and it is why tracking codes from other sites need to be allowed one by one.') ?></p>
  <form method="post" action="<?= $self ?>?r=security" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?php foreach ($options as $value => [$label, $hint]): ?>
      <label class="check check-top"><input type="radio" name="csp" value="<?= $e($value) ?>"<?= $cspMode === $value ? ' checked' : '' ?>> <span><strong><?= $label ?></strong><br><small class="muted"><?= $hint ?></small></span></label>
    <?php endforeach ?>
    <p class="muted"><?= $t('Saving rebuilds the live site straight away. The admin and the previews always keep their own strict policy.') ?></p>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <p class="muted"><?= $t('The policy is the <code>Content-Security-Policy</code> header in the <code>.htaccess</code> that every build writes to the web root. “Report only” sends it as <code>Content-Security-Policy-Report-Only</code>; “Off” leaves the header out. Addresses for the custom code are added on the Custom code page. Stored as <code>csp</code> in <code>var/settings.json</code>, a setting of this server: site files and assistants can\'t change it.') ?></p>
      <p><a href="<?= $self ?>?r=code"><?= $t('Custom code') ?></a></p>
    </details>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save security settings') ?></button></p>
  </form>
</section>

<section class="widget settings-section" id="two-step-policy">
  <h2><?= $t('Two-step login') ?></h2>
  <p class="muted"><?= $t('With two-step login, people type a code from an app on their phone after their password. It is optional unless you require it here.') ?></p>
  <form method="post" action="<?= $self ?>?r=security-2fa" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="require_2fa" value="0">
    <label class="check"><input type="checkbox" name="require_2fa" value="1"<?= $require2fa ? ' checked' : '' ?>> <?= $t('Require two-step login for everyone') ?></label>
    <p class="muted"><?= $t('People who haven’t set it up are asked to do so the next time they open the admin, and can’t do anything else until they have. Turn it on for yourself first, on your Profile page.') ?></p>
    <p class="muted"><?= $t('Who has it turned on, and resetting it for a lost phone, are on the Users page.') ?> <a href="<?= $self ?>?r=users"><?= $t('Users') ?></a></p>
    <p><button class="btn" type="submit"><?= $t('Save') ?></button></p>
  </form>
</section>
