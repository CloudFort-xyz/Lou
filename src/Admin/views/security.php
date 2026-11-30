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

<section class="widget settings-section">
  <h2><?= $t('Two-step login') ?></h2>
  <p class="muted"><?= $require2fa ? $t('Two-step login is required for everyone.') : $t('Two-step login is optional.') ?> <a href="<?= $self ?>?r=users"><?= $t('Change it on the Users page') ?></a></p>
</section>
