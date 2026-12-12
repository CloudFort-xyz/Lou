<?php
/**
 * Theme → Custom CSS: one code box for site-wide CSS, saved to the admin's draft. The plain explanation and the
 * status come first; where the file lives and how it is linked are folded away.
 * @var callable $e
 * @var Lou\Admin\I18n $t
 * @var string $css
 * @var list<string> $problems
 * @var list<string> $warnings
 * @var bool $live
 * @var bool $drafted
 * @var bool $staged
 * @var int $lines
 */
?>
<div class="page-head"><h1><?= $t('Custom CSS') ?></h1></div>

<div class="alert"><strong><?= $t('For small changes to how the site looks.') ?></strong> <?= $t('These styles are added to every page after the theme\'s own styles, so they win over them. They stay when you switch to another theme or upload a new one.') ?></div>

<?php if ($problems): ?>
  <div class="alert alert-error" role="alert"><strong><?= $t('Not saved.') ?></strong><ul><?php foreach ($problems as $p): ?><li><?= $e($p) ?></li><?php endforeach ?></ul></div>
<?php elseif ($warnings): ?>
  <div class="alert" role="status"><strong><?= $t('Check the CSS.') ?></strong> <?= $t('Browsers skip what they can\'t read, which can also break the rules after it.') ?><ul><?php foreach ($warnings as $w): ?><li><?= $e($w) ?></li><?php endforeach ?></ul></div>
<?php endif ?>

<?php if ($staged): ?>
  <div class="alert"><?= $t('A change to the custom CSS is waiting for review on staging.') ?> <a href="<?= $self ?>?r=review#staging"><?= $t('Go to Review') ?></a></div>
<?php endif ?>
<?php if ($drafted): ?>
  <div class="alert"><?= $t('Your draft changes the custom CSS. Open the preview on the Review page to see it, then submit it.') ?> <a href="<?= $self ?>?r=review#draft"><?= $t('Go to Review') ?></a></div>
<?php endif ?>

<form method="post" action="<?= $self ?>?r=custom-css" class="code-form">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <p class="muted"><?= $live ? $t('The live site uses custom CSS.') : $t('The live site has no custom CSS yet.') ?>
    <?= $lines ? '· ' . $t('{n} line|{n} lines', ['n' => $lines]) : '' ?></p>
  <label for="custom-css"><?= $t('CSS for every page') ?></label>
  <textarea id="custom-css" name="css" rows="22" class="snippet-input" spellcheck="false" autocapitalize="off" autocomplete="off" data-tab-indent aria-describedby="custom-css-help"
    placeholder="<?= $e(".hero h1 {\n  letter-spacing: -0.02em;\n}") ?>"><?= $e($css) ?></textarea>
  <p class="muted small" id="custom-css-help"><?= $t('Tab indents and Shift+Tab outdents. To leave the box with the keyboard, press Esc, then Tab.') ?></p>
  <p class="muted"><?= $t('Saving puts the changes in your draft. Nothing changes on the live site until they are published on the Review page. Empty the box and save to remove the custom CSS.') ?></p>
  <p><button class="btn btn-primary" type="submit"><?= $t('Save custom CSS') ?></button></p>
</form>

<details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
  <ul class="muted">
    <li><?= $t('Stored in <code>site/custom.css</code>, not in the theme. Builds publish it as <code>/custom.css</code> with a version number for caching, and link it right before <code>&lt;/head&gt;</code> on every page, also in previews and the editor.') ?></li>
    <li><?= $t('Only CSS rules: HTML tags such as <code>&lt;style&gt;</code> are refused. The site\'s strict security policy blocks fonts, images and <code>@import</code> from other sites, so upload them to the site and use their <code>/assets/</code> address.') ?></li>
    <li><?= $t('AI assistants can change it too (the file <code>custom.css</code>). Their changes go through Review like yours.') ?></li>
    <li><?= $t('It is part of the design in backups and in the current theme\'s download. Bigger changes belong in the theme\'s own stylesheets.') ?></li>
  </ul>
</details>
