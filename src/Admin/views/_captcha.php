<?php
/**
 * The spam check inside the login and "forgot password" forms. $captcha comes from AdminApp::captchaView(); the form
 * tag gets the attributes from $captchaAttrs($captcha).
 * @var callable $e
 * @var Lou\Admin\I18n $t
 * @var array{type: string, siteKey: string, challenge: string} $captcha
 */
?>
<?php if ($captcha['type'] === 'builtin'): ?>
  <input type="hidden" name="pow" value="">
  <p class="muted login-check"><?= $t('A quick automatic security check runs in your browser before you are let in. There is nothing to click.') ?></p>
<?php elseif ($captcha['type'] === 'turnstile'): ?>
  <div class="cf-turnstile" data-sitekey="<?= $e($captcha['siteKey']) ?>" data-language="<?= $e($uiLang) ?>"></div>
  <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
<?php elseif ($captcha['type'] === 'recaptcha'): ?>
  <input type="hidden" name="g-recaptcha-response" value="">
  <p class="muted login-check"><?= $t('This page is protected by Google reCAPTCHA.') ?></p>
  <script src="https://www.google.com/recaptcha/api.js?render=<?= rawurlencode($captcha['siteKey']) ?>" async defer></script>
<?php endif ?>
<script src="<?= $e($endpoint) ?>/captcha.js" defer></script>
