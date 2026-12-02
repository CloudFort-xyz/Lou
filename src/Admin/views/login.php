<div class="login-wrap">
  <p class="login-brand">Lou</p>
  <?php $captcha ??= null; ?>
  <form method="post" action="<?= $self ?>?r=login" class="card login"<?php if ($captcha && $captcha['type'] === 'builtin'): ?> data-pow-challenge="<?= $e($captcha['challenge']) ?>"<?php elseif ($captcha && $captcha['type'] === 'recaptcha'): ?> data-recaptcha="<?= $e($captcha['siteKey']) ?>"<?php endif ?>>
    <h1><?= $e($siteName) ?></h1>
    <?php if ($error): ?><p class="alert alert-error"><?= $e($error) ?></p><?php endif ?>
    <label><?= $t('User name') ?> <input name="user" autocomplete="username" required autofocus value="<?= $e($name ?? '') ?>"></label>
    <label><?= $t('Password') ?> <input name="password" type="password" autocomplete="current-password" required></label>
<?php if ($captcha) { require __DIR__ . '/_captcha.php'; } ?>
    <button class="btn btn-primary" type="submit"><?= $t('Log in') ?></button>
    <p class="login-extra"><a href="<?= $self ?>?r=forgot"><?= $t('Forgot your password?') ?></a></p>
  </form>
</div>
