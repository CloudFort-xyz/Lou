<?php
/**
 * The site's theme: plain status first (last upload, anything waiting for review), then the upload form.
 * How the upload decides what to change, and the file counts, are folded away.
 * @var callable $e
 */
?>
<div class="page-head"><h1><?= $t('Theme') ?></h1></div>

<section class="widget settings-section">
  <h2><?= $t('Current theme') ?></h2>
  <p><?= $t('The theme is how the site looks: its page templates, styles, scripts and design images. Page texts, menus, settings and uploaded photos are not part of it, so they stay as they are when the theme changes.') ?></p>
  <?php if ($last): ?>
    <p><?= $t('Last theme upload: <strong>{name}</strong>, {!time}, by {who}.', ['name' => $last['name'] !== '' ? $last['name'] : '?', 'time' => $time((string) $last['at']), 'who' => (string) ($last['actor'] ?? '?')]) ?></p>
  <?php else: ?>
    <p class="muted"><?= $t('No theme has been uploaded here yet. The site uses the theme it was installed with.') ?></p>
  <?php endif ?>
  <?php if ($themeStaged): ?>
    <div class="alert"><?= $t('Theme changes are waiting for review on staging ({changes}).', ['changes' => $t->plain('{n} file|{n} files', ['n' => $themeStaged])]) ?> <a href="<?= $self ?>?r=review#staging"><?= $t('Go to Review') ?></a></div>
  <?php endif ?>
  <?php if ($themeDrafted): ?>
    <div class="alert"><?= $t('Your draft has theme changes that are not submitted yet ({changes}).', ['changes' => $t->plain('{n} file|{n} files', ['n' => $themeDrafted])]) ?> <a href="<?= $self ?>?r=review#draft"><?= $t('Go to Review') ?></a></div>
  <?php endif ?>
</section>

<section class="widget settings-section" id="upload">
  <h2><?= $t('Upload a new theme') ?></h2>
  <p><?= $t('<strong>Design only:</strong> the site\'s templates, styles, scripts and design images are updated from the zip. Page texts, menus, settings and uploaded photos on this server are never changed, even if the zip contains them. Nothing goes live until you have checked a preview and published it.') ?></p>
  <form method="post" action="<?= $self ?>?r=design-upload" enctype="multipart/form-data" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label><?= $t('Site zip') ?> <input type="file" name="site" accept=".zip" required></label>
    <label class="check"><input type="checkbox" name="review" value="1" checked> <?= $t('Send it to Review right away, with a preview') ?></label>
    <p><button class="btn btn-primary" type="submit"><?= $t('Upload the design') ?></button></p>
  </form>
  <details class="fold fold-small">
    <summary><?= $t('How it works') ?></summary>
    <p><?= $t('Use a zip of the client site\'s repository (GitHub: Code → Download ZIP) or any zip with a <code>site/</code> folder, up to {max}.', ['max' => $maxUpload]) ?>
      <?= $t('Files under <code>templates/</code> and <code>assets/</code> follow the zip, except files changed on the server since the last deploy: those keep the server\'s version and are listed after the upload.') ?>
      <?= $t('Content, <code>menu.json</code>, <code>config.php</code> and editor uploads are never touched. Templates go through the same safety checks as assistants\' templates.') ?></p>
    <p><?= $t('The changes land in your draft. With “Send it to Review” ticked and nothing else in your draft, they are submitted to staging at once and the preview is built; otherwise submit them under Review yourself.') ?></p>
  </details>
  <details class="fold fold-small">
    <summary><?= $t('Technical details') ?></summary>
    <p><?= $t('Theme files on this site: templates {templates}, styles and scripts {code}, other files in <code>assets/</code> {images} (not counting <code>assets/uploads/</code>).', ['templates' => $templates, 'code' => $code, 'images' => $images]) ?></p>
    <p class="muted"><?= $baseline
        ? $t('Lou remembers which theme files the last published upload or deploy wrote (<code>var/deploy-design.json</code>), so it can tell which files were changed on the server since.')
        : $t('There is no record of an earlier upload or deploy yet (<code>var/deploy-design.json</code>), so the first upload proposes every theme file that differs from the zip. Check the diffs in Review.') ?></p>
  </details>
</section>
