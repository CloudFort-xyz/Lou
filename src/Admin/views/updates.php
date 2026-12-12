<?php /** @var callable $e */ ?>
<div class="page-head"><h1><?= $t('Updates') ?></h1></div>

<section class="widget settings-section">
  <h2>Lou <?= $e($version) ?><?php if ($sameAs !== ''): ?> <small class="muted"><?= $t('same as release {version}', ['version' => $sameAs]) ?></small><?php endif ?></h2>
  <?php if ($updated): ?>
    <div class="alert alert-ok"><?= $t('Updated from {from} to {to} on {!time}.', ['from' => $updated['from'], 'to' => $updated['to'], 'time' => $time((string) $updated['at'])]) ?><?= empty($updated['signed']) ? ' ' . $t('The zip was not signed.') : '' ?></div>
  <?php endif ?>
  <?php if ($needsBuild): ?>
    <div class="notice notice-warn"><strong><?= $t('Rebuild the site once so it uses the new version.') ?></strong>
      <form method="post" action="<?= $self ?>?r=rebuild" class="inline"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button class="btn btn-primary" type="submit"<?= $jobWaiting ? ' disabled aria-describedby="update-job"' : '' ?>><?= $t('Rebuild now') ?></button></form></div>
  <?php endif ?>
  <?php if ($blocked): ?>
    <p><?= $e($blocked) ?></p>
  <?php else: ?>
    <?php if ($channel === 'main'): ?>
      <div class="alert"><?= $t('This install follows the <strong>main branch</strong>: pre-release builds with the newest changes, signed like releases but less tested. <code>.env.php</code> sets this (<code>update_channel</code>).') ?></div>
    <?php endif ?>
    <p class="muted"><?= $t('Updating changes Lou itself only. Your content, images, design, form submissions, settings and passwords stay as they are, and the site keeps running.') ?> <a href="<?= $self ?>?r=theme"><?= $t('The site\'s look is changed under Theme.') ?></a></p>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <p class="muted"><?= $t('The update replaces Lou\'s code, then the site is rebuilt with it.') ?> <?= $signed ? $t('Every update zip is checked against Lou’s release signature.') : $t('This install does not check release signatures yet (no release key), only that the files match the zip’s own list.') ?></p>
      <?php if ($commit !== ''): ?>
        <p class="muted"><?= $t('Built from commit {commit}.', ['commit' => substr($commit, 0, 12)]) ?><?php if ($sameAs !== ''): ?> <?= $t('Release {version} was made from the same commit, so this build has exactly its code.', ['version' => $sameAs]) ?><?php endif ?></p>
      <?php endif ?>
      <?php if ($channel === 'main'): ?>
        <p class="muted"><?= $t('Releases are made from the main branch, so the newest main build always has everything a release has. This install is never offered a release, only newer main builds, and not a build of the commit it already runs.') ?></p>
      <?php endif ?>
    </details>

    <?php if ($jobWaiting): /** @var Lou\Build\Job $jobWaiting */ ?>
      <div class="notice notice-warn" id="update-job"><strong><?= $jobWaiting->kind() === Lou\Build\Job::REBUILD ? $t('Finish the rebuild first.') : $t('Finish the publish first.') ?></strong>
        <?= $t('It isn\'t done yet, so the live site doesn\'t show it. Lou can be updated once it is finished or cancelled.') ?>
        <a class="btn" href="<?= $self ?>?r=job&amp;job=<?= $e($jobWaiting->id) ?>"><?= $jobWaiting->paused() ? $t('Continue') : $t('Show progress') ?></a></div>
    <?php endif ?>
    <?php if ($checkError): ?><div class="alert alert-error"><?= $e($checkError) ?></div><?php endif ?>
    <?php if ($check): ?>
      <?php if (!empty($check['newer']) && (string) $check['version'] !== $version && ($check['channel'] ?? 'stable') === $channel): ?>
        <div class="alert"><strong><?= $t('Lou {version} is available.', ['version' => $check['version']]) ?></strong> <a href="<?= $e($check['page']) ?>" target="_blank" rel="noopener"><?= $t('What’s new') ?></a></div>
        <form method="post" action="<?= $self ?>?r=update" class="inline" data-confirm="<?= $t('Update Lou to {version}? A backup first is a good idea.', ['version' => $check['version']]) ?>">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <button class="btn btn-primary" type="submit"<?= $jobWaiting ? ' disabled aria-describedby="update-job"' : '' ?>><?= $t('Update to {version}', ['version' => $check['version']]) ?></button>
        </form>
      <?php else: ?>
        <p><?= $t('You have the latest version (checked {!time}).', ['time' => $time((string) $check['checked'])]) ?></p>
      <?php endif ?>
    <?php endif ?>
    <form method="post" action="<?= $self ?>?r=update-check" class="inline">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <button class="btn" type="submit"><?= $t('Check for updates') ?></button>
    </form>

    <details class="fold"><summary><h3><?= $t('Upload a release') ?></h3> <small class="muted"><?= $t('for servers that can\'t reach GitHub') ?></small></summary>
    <p class="muted"><?= $t('For servers that can\'t reach GitHub: download <code>lou-&lt;version&gt;.zip</code> from the {!releases} and upload it here (up to {max}). Unpacking the zip over the install with FTP works too, then rebuild here.', ['max' => $maxUpload, 'releases' => '<a href="' . $e($releases) . '" target="_blank" rel="noopener">' . $t('releases page') . '</a>']) ?></p>
    <form method="post" action="<?= $self ?>?r=update-upload" enctype="multipart/form-data" class="stack">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <?= Lou\Admin\FileDrop::html($t('Release zip'), $t('Drop the file here, or choose it.'), $t('Choose file'), ['name' => 'release', 'accept' => '.zip', 'required' => true]) ?>
      <label class="check"><input type="checkbox" name="allow_older" value="1"> <?= $t('Allow an older version (going back after a bad update)') ?></label>
      <?php if ($unsignedAllowed): ?><p class="muted"><?= $t('Unsigned zips (test builds) are allowed on this install by <code>.env.php</code>. You’ll see a security warning and confirm before one is installed.') ?></p><?php endif ?>
      <p><button class="btn" type="submit"<?= $jobWaiting ? ' disabled aria-describedby="update-job"' : '' ?>><?= $t('Upload and update') ?></button></p>
    </form>
    </details>
  <?php endif ?>

</section>

<section class="widget settings-section" id="rebuild">
  <h2><?= $t('Rebuild the live site') ?></h2>
  <p class="muted"><?= $t('Builds every page of the live site again from what is already published. Nothing new is published and no content changes. Use it after a Lou update, after files were changed on the server (for example over FTP), or when a page looks out of date.') ?></p>
  <form method="post" action="<?= $self ?>?r=rebuild" class="inline">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <button class="btn" type="submit"<?= $jobWaiting ? ' disabled aria-describedby="update-job"' : '' ?>><?= $t('Rebuild the live site') ?></button>
  </form>
  <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
    <p class="muted"><?= $t('Lou renders every page from <code>site/</code> (content, templates, settings) into a new folder and swaps it in only when it is finished, so visitors never see a half-built site. Big sites are built in parts with a progress bar. If the page is left, the rebuild waits and can be continued from any admin page.') ?></p>
    <p class="muted"><?= $t('Changes waiting for review are not included: they go live when they are published on Review. Preview links are rebuilt after it.') ?></p>
    <p class="muted"><?= $t('The same from the command line, in the install folder:') ?></p>
    <?= Lou\Admin\CopyField::text('rebuild-cli', 'php lou build', $t('Copy {what}', ['what' => 'php lou build']), $t('Copy')) ?>
  </details>
</section>

<?php if (!empty($pluginUpdates)): ?>
<section class="widget settings-section">
  <h2><?= $t('Plugin updates') ?></h2>
  <ul>
    <?php foreach ($pluginUpdates as $p): ?>
      <li><?= $t('{name}: {from} → {to}', ['name' => $p['name'], 'from' => $p['from'], 'to' => $p['to']]) ?></li>
    <?php endforeach ?>
  </ul>
  <p><a class="btn btn-primary" href="<?= $self ?>?r=plugins"><?= $t('Update on the Plugins page') ?></a></p>
</section>
<?php endif ?>
