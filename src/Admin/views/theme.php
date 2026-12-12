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
  <p><?= $t('For small style changes that stay when the theme changes, use {!css}.', ['css' => '<a href="' . $self . '?r=custom-css">' . $t('Custom CSS') . '</a>']) ?></p>
  <?php if ($last): ?>
    <p><?= $t('Last theme upload: <strong>{name}</strong>, {!time}, by {who}.', ['name' => $last['name'] !== '' ? $last['name'] : '?', 'time' => $time((string) $last['at']), 'who' => (string) ($last['actor'] ?? '?')]) ?></p>
  <?php else: ?>
    <p class="muted"><?= $t('No theme has been uploaded here yet. The site uses the theme it was installed with.') ?></p>
  <?php endif ?>
  <form method="post" action="<?= $self ?>?r=theme-download" class="inline">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="current">
    <button class="btn" type="submit" title="<?= $t('A zip you can upload under Theme on this or another Lou site. It holds only the design: no page texts, settings or uploaded photos.') ?>"><?= $t('Download the current theme') ?></button></form>
  <?php if ($themeStaged): ?>
    <div class="alert"><?= $t('Theme changes are waiting for review on staging ({changes}).', ['changes' => $t->plain('{n} file|{n} files', ['n' => $themeStaged])]) ?> <a href="<?= $self ?>?r=review#staging"><?= $t('Go to Review') ?></a></div>
  <?php endif ?>
  <?php if ($themeDrafted): ?>
    <div class="alert"><?= $t('Your draft has theme changes that are not submitted yet ({changes}).', ['changes' => $t->plain('{n} file|{n} files', ['n' => $themeDrafted])]) ?> <a href="<?= $self ?>?r=review#draft"><?= $t('Go to Review') ?></a></div>
  <?php endif ?>
</section>

<section class="widget settings-section" id="themes">
  <h2><?= $t('Themes') ?></h2>
  <?php if (!$themes): ?>
    <p class="muted"><?= $t('Every theme you upload is kept here, so you can preview it on the current content or switch back to it later.') ?></p>
  <?php else: ?>
    <p class="muted"><?= $t('Preview a theme on the current content without changing anything, or switch to it. A switch goes to Review first, like any other change.') ?></p>
    <?php if ($previewError): ?>
      <div class="alert alert-error"><strong><?= $t('This theme cannot show the current content yet.') ?></strong> <?= $e($previewError['message']) ?>
        <ul><?php foreach ($previewError['errors'] as $err): ?><li><?= $e($err) ?></li><?php endforeach ?></ul></div>
    <?php endif ?>
    <table class="table list table-stack">
      <thead><tr><th><?= $t('Theme') ?></th><th><?= $t('Added') ?></th><th><span class="sr"><?= $t('Actions') ?></span></th></tr></thead>
      <tbody>
      <?php foreach ($themes as $th): $inUse = $th['id'] === $activeId; ?>
        <tr><td><strong><?= $e($th['name']) ?></strong><?php if ($inUse): ?> <span class="badge"><?= $t('In use') ?></span><?php endif ?></td>
          <td><?= $time((string) $th['at']) ?><?php if (!empty($th['by'])): ?> <span class="muted">· <?= $e($th['by']) ?></span><?php endif ?></td>
          <td class="cell-actions">
            <form method="post" action="<?= $self ?>?r=theme-download" class="inline">
              <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($th['id']) ?>">
              <button class="btn" type="submit" title="<?= $t('A zip you can upload under Theme on this or another Lou site') ?>"><?= $t('Download') ?></button></form>
            <?php if (!$inUse): ?>
            <form method="post" action="<?= $self ?>?r=theme-preview" class="inline" target="_blank">
              <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($th['id']) ?>">
              <button class="btn" type="submit" title="<?= $t('Builds a fresh preview on the current content and opens it in a new tab') ?>"><?= $t('Preview') ?></button></form>
            <form method="post" action="<?= $self ?>?r=theme-activate" class="inline" data-confirm="<?= $t('Switch to {name}? The whole design is replaced in your draft and sent to Review with a preview. Nothing goes live until it is published.', ['name' => $th['name']]) ?>">
              <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($th['id']) ?>">
              <button class="btn btn-primary" type="submit"><?= $t('Use this theme') ?></button></form>
            <form method="post" action="<?= $self ?>?r=theme-delete" class="inline" data-confirm="<?= $t('Delete the theme {name} from the library? The site does not change.', ['name' => $th['name']]) ?>">
              <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($th['id']) ?>">
              <button class="btn btn-link link-danger" type="submit"><?= $t('Delete') ?></button></form>
            <?php endif ?>
          </td></tr>
      <?php endforeach ?>
      </tbody>
    </table>
    <details class="fold fold-small">
      <summary><?= $t('Technical details') ?></summary>
      <p class="muted"><?= $t('Themes are kept in <code>var/themes/</code>, outside the web root: only <code>templates/</code> and <code>assets/</code> (without <code>assets/uploads/</code>). A preview builds the live content with that theme at a secret link, and is rebuilt after every publish. Switching makes the design exactly the theme\'s, so changes made on the server since the last upload are replaced; the result page lists them, and History can bring them back.') ?></p>
      <p class="muted"><?= $t('A downloaded theme zip has <code>site/templates/</code> and <code>site/assets/</code>, plus a placeholder <code>site/config.php</code> and an empty <code>site/content/</code> so the upload recognises it. <strong>Download the current theme</strong> takes the design in use right now, including changes made on the server since the last upload.') ?></p>
      <ul><?php foreach ($themes as $th): ?><li><code><?= $e($th['id']) ?></code>: <?= $e($th['name']) ?>, <?= $e($t->plain('{n} file|{n} files', ['n' => (int) $th['files']])) ?>, <?= $e(number_format(((int) $th['bytes']) / 1024, 0)) ?> KB</li><?php endforeach ?></ul>
    </details>
  <?php endif ?>
</section>

<section class="widget settings-section" id="upload">
  <h2><?= $t('Upload a new theme') ?></h2>
  <p><?= $t('<strong>Design only:</strong> the site\'s templates, styles, scripts and design images are updated from the zip. Page texts, menus, settings and uploaded photos on this server are never changed, even if the zip contains them. Nothing goes live until you have checked a preview and published it.') ?> <?= $t('The zip is also kept under Themes.') ?></p>
  <form method="post" action="<?= $self ?>?r=design-upload" enctype="multipart/form-data" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?= Lou\Admin\FileDrop::html($t('Site zip'), $t('Drop the file here, or choose it.'), $t('Choose file'), ['name' => 'site', 'accept' => '.zip', 'required' => true]) ?>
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
