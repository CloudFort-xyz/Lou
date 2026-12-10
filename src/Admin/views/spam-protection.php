<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $captchaName */
use Lou\Admin\FoldCard;

$sel = static fn (string $a, string $b): string => $a === $b ? ' selected' : '';
$options = [
    'builtin'   => $t('Built-in check (default, no outside service)'),
    'none'      => $t('No extra check'),
    'turnstile' => 'Cloudflare Turnstile',
    'recaptcha' => 'Google reCAPTCHA v3',
];
$services = [
    'turnstile' => ['Cloudflare Turnstile', 'https://dash.cloudflare.com/?to=/:account/turnstile', $t('In the Cloudflare dashboard, open Turnstile, add a widget for the site\'s domain and copy its site key and secret key. It is free, and the site doesn\'t have to use Cloudflare otherwise.')],
    'recaptcha' => ['Google reCAPTCHA v3', 'https://www.google.com/recaptcha/admin/create', $t('In the reCAPTCHA admin console, register the site with reCAPTCHA v3 (score based) and the site\'s domain, then copy the site key and secret key.')],
];
$short = ['builtin' => $t('Built-in check'), 'none' => $t('No extra check'), 'turnstile' => 'Cloudflare Turnstile', 'recaptcha' => 'Google reCAPTCHA v3'];
$formSummary = [];
foreach ($forms as $id => $f) {
    $formSummary[] = $e($id) . ': ' . ($short[$f['captcha']] ?? $e($f['captcha']));
}
?>
<div class="page-head"><h1><?= $t('Spam protection') ?></h1><?php require __DIR__ . '/_fold-all.php' ?></div>

<div class="fold-cards">
<?php if ($formsOn): // the Forms plugin's part: only while it is enabled ?>
<?= FoldCard::open('forms', $t('Forms and sign-ups'), $formSummary ? implode(' · ', $formSummary) : $t('The site has no forms.')) ?>
  <p class="muted"><?= $t('Every form on the site is always protected by a hidden trap field that only programs fill in, a minimum time to fill it in, a check that it was sent from this site, and a limit on how often one visitor can send it. When spam still gets through, add a security check to that form here.') ?></p>
  <form method="post" action="<?= $self ?>?r=spam-protection" class="stack stack-wide">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?php if (!$forms): ?><p class="muted"><?= $t('The site has no forms.') ?></p><?php endif ?>
    <div class="form-protections">
    <?php foreach ($forms as $id => $f): ?>
      <fieldset class="form-protection">
        <legend><strong><?= $e($id) ?></strong> <small class="muted"><?= $e(implode(', ', $f['fields'])) ?></small></legend>
        <label><?= $t('Security check') ?>
          <select name="captcha_<?= $e($id) ?>">
            <?php foreach ($options as $value => $label): ?>
              <option value="<?= $e($value) ?>"<?= $sel($f['captcha'], $value) ?><?= $value !== 'none' && $value !== 'builtin' && !$keysReady[$value] && $f['captcha'] !== $value ? ' disabled' : '' ?>><?= $e($label) ?><?= $value !== 'none' && $value !== 'builtin' && !$keysReady[$value] ? ' (' . $t('add its keys below') . ')' : '' ?></option>
            <?php endforeach ?>
          </select>
        </label>
        <?php if (!$f['fromAdmin']): ?><p class="muted"><small><?= $t('Currently set by the site’s files. Saving here makes it a setting of this server, which site files and assistants can’t change.') ?></small></p><?php endif ?>
        <details class="fold fold-small"><summary><?= $t('Limit per visitor') ?>: <?= $t('{max} in {minutes} minutes', ['max' => $f['limit']['max'], 'minutes' => intdiv($f['limit']['window'], 60)]) ?></summary>
          <div class="cols">
            <label><?= $t('Submissions') ?> <input type="number" name="max_<?= $e($id) ?>" value="<?= (int) $f['limit']['max'] ?>" min="1" max="1000" required></label>
            <label><?= $t('In this many minutes') ?> <input type="number" name="minutes_<?= $e($id) ?>" value="<?= intdiv((int) $f['limit']['window'], 60) ?>" min="1" max="1440" required></label>
          </div>
          <p class="muted"><?= $t('A visitor who sends more gets “Too many submissions, please try again later.” Visitors are told apart by a hash of their address; people sharing one office network share the limit.') ?></p>
        </details>
      </fieldset>
    <?php endforeach ?>
    </div>

    <details class="fold fold-small"><summary><?= $t('How the checks compare') ?></summary>
      <ul>
        <li><?= $t('<strong>Built-in check:</strong> the visitor\'s browser solves a small puzzle while they type (proof of work, a fraction of a second), nothing to click. No outside service sees your visitors and nothing needs setting up. It stops simple spam programs; a spammer using a real browser can still get through, slowly.') ?></li>
        <li><?= $t('<strong>Cloudflare Turnstile:</strong> stronger against advanced bots, usually nothing to click, free. Cloudflare sees who opens the page.') ?></li>
        <li><?= $t('<strong>Google reCAPTCHA v3:</strong> invisible, gives each visitor a score. Google sees who opens the page, which may need a mention in the privacy policy or cookie consent.') ?></li>
      </ul>
      <p class="muted"><?= $t('All three need JavaScript, so a form with a check can\'t be sent from a browser without it. The site\'s strict security policy already allows Turnstile and reCAPTCHA. Templates show an outside check where they call <code>$v->captcha(\'form id\')</code>.') ?></p>
      <label><?= $t('Strength of the built-in check') ?>
        <select name="strength">
          <option value="light"<?= $sel($strength, 'light') ?>><?= $t('Light (fastest for old phones)') ?></option>
          <option value="normal"<?= $sel($strength, 'normal') ?>><?= $t('Normal (recommended)') ?></option>
          <option value="strong"<?= $sel($strength, 'strong') ?>><?= $t('Strong (a few seconds on slow phones)') ?></option>
        </select>
      </label>
      <p class="muted"><?= $t('Also used by the login\'s built-in check. Stored as <code>protection</code> in <code>var/settings.json</code>; each form\'s choice here wins over <code>captcha</code> and <code>rate_limit</code> in <code>site/config.php</code>.') ?></p>
    </details>
    <p class="muted"><?= $t('Saving rebuilds the live site straight away.') ?></p>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save spam protection') ?></button></p>
  </form>
<?= FoldCard::close() ?>
<?php endif ?>

<?= FoldCard::open('keys', $t('Captcha services'), implode(' · ', array_map(
    static fn (string $type, array $s): string => $e($s[0]) . ': ' . ($keysReady[$type] ? $t('Ready') : $t('Not set up')),
    array_keys($services), $services))) ?>
  <p class="muted"><?= $t('Only needed for Cloudflare Turnstile or Google reCAPTCHA. The built-in check needs no keys.') ?></p>
  <?php foreach ($services as $type => [$name, $url, $how]): $k = $keys[$type]; ?>
    <details class="fold"<?= $k['siteKey'] !== '' && !$k['hasSecret'] ? ' open' : '' ?>><summary><h3><?= $e($name) ?></h3> <small class="muted"><?= $keysReady[$type] ? $t('Ready') : $t('Not set up') ?><?= $loginProvider === $type ? ' · ' . $t('used by the login') : '' ?></small></summary>
      <p class="muted"><?= $how ?> <a href="<?= $e($url) ?>" target="_blank" rel="noopener"><?= $t('Open the dashboard') ?></a></p>
      <form method="post" action="<?= $self ?>?r=spam-keys" class="stack" autocomplete="off">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="service" value="<?= $e($type) ?>">
        <div class="cols">
          <label><?= $t('Site key') ?> <input name="site_key" value="<?= $e($k['siteKey']) ?>" maxlength="200" autocapitalize="off" spellcheck="false"></label>
          <label><?= $t('Secret key') ?> <input type="password" name="secret" maxlength="500" autocomplete="new-password" placeholder="<?= $k['hasSecret'] ? $t('Saved. Leave empty to keep it') : '' ?>"></label>
          <?php if ($type === 'recaptcha'): ?>
            <label><?= $t('Lowest score let through') ?> <input type="number" name="min_score" value="<?= $e(number_format($minScore, 1)) ?>" min="0.1" max="0.9" step="0.1"></label>
          <?php endif ?>
        </div>
        <p class="muted"><?= $t('A new secret key is checked with the service before it is saved, so a typo can\'t break the login or the forms. The secret is stored outside the web root in <code>var/secrets.json</code> and is never shown again.') ?></p>
        <p class="actions">
          <button class="btn btn-primary" type="submit"><?= $t('Check and save') ?></button>
          <?php if ($keysReady[$type]): ?><button class="btn" type="submit" name="remove" value="1" formnovalidate data-confirm="<?= $t('Remove these keys?') ?>"><?= $t('Remove keys') ?></button><?php endif ?>
        </p>
      </form>
    </details>
  <?php endforeach ?>
<?= FoldCard::close() ?>
</div>
