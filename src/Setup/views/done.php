<?php /** @var callable $e */ ?>
<section class="card">
<?php if ($already): ?>
  <h1>Lou is installed</h1>
  <p>This site is already set up, so the installer is switched off.</p>
<?php else: ?>
  <h1>Done</h1>
  <p>The site was built and your admin account is ready.</p>
  <?php if ($warnings): ?>
    <div class="alert"><strong>Notes from the build</strong><ul><?php foreach ($warnings as $w): ?><li><?= $e($w) ?></li><?php endforeach ?></ul></div>
  <?php endif ?>
<?php endif ?>
<?php if (!$already): ?>
  <h2>Your admin address</h2>
  <p>The admin has a secret address, so nobody else can find its login page:</p>
  <p><code class="admin-url"><?= $e(rtrim($site, '/') . $admin) ?></code></p>
  <p><strong>Bookmark it now.</strong> Every other address shows the site's "page not found" page. You can change it later under Settings → Security. If you lose it, run <code>php lou admin-url</code> on the server, or look for <code>admin_slug</code> in <code>var/settings.json</code>.</p>
  <p><a class="btn btn-primary" href="<?= $e($admin) ?>">Open the admin</a> <a class="btn" href="/">View the site</a></p>
<?php else: ?>
  <p><a class="btn" href="/">View the site</a></p>
<?php endif ?>
  <p class="muted">Next: set up the cron jobs for retries and nightly backups (see INSTALL.md), and copy backups off the server from time to time.</p>
</section>
