<?php
/** @var callable $e */
use Lou\Admin\CopyField;
use Lou\Admin\FoldCard;

$value = $configured ? $current : ($suggested ?: $current);
$sel = static fn (string $a, string $b): string => $a === $b ? ' selected' : '';
?>
<div class="page-head"><h1><?= $t('Settings') ?></h1><?php require __DIR__ . '/_fold-all.php' ?></div>

<div class="fold-cards">
<?= FoldCard::open('site-address', $t('Site address'), $configured ? $e($current) : $t('The site address is not set yet.'),
    $configured ? null : [$t('Not set'), 'err'], $saved || !$configured) ?>
  <?php if ($saved): ?><div class="alert alert-ok"><?= $t('Saved. The live site was rebuilt with the new address.') ?></div><?php endif ?>
  <?php if (!$configured): ?>
    <div class="alert alert-error"><strong><?= $t('The site address is not set yet.') ?></strong><?= $current !== '' ? ' ' . $t('It is still the example, <code>{url}</code>.', ['url' => $current]) : '' ?> <?= $t('Until it is, the sitemap and search engine links are wrong.') ?></div>
  <?php endif ?>
  <form method="post" action="<?= $self ?>?r=settings" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label><?= $t('Site address') ?>
      <input type="url" name="base_url" value="<?= $e($value) ?>" required placeholder="https://www.example.hu" pattern="https?://[^/?#]+/?">
    </label>
    <p class="muted"><?= $t('The address visitors type to reach the site, such as https://www.example.hu. Saving rebuilds the live site.') ?></p>
    <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
      <p class="muted"><?= $t('Used for the sitemap, canonical and hreflang links, preview and share links, and the assistant bridge URL. No path. It overrides <code>base_url</code> in <code>site/config.php</code>.') ?></p>
    </details>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save address') ?></button></p>
  </form>
<?= FoldCard::close() ?>

<?= FoldCard::open('admin-language', $t('Admin language'),
    $adminLanguage === '' ? $t('Follow each browser\'s language') : $e(Lou\Admin\I18n::LANGUAGES[$adminLanguage] ?? $adminLanguage), null, $adminLanguageSaved) ?>
  <?php if ($adminLanguageSaved): ?><div class="alert alert-ok"><?= $t('Saved.') ?></div><?php endif ?>
  <form method="post" action="<?= $self ?>?r=admin-language" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <label><?= $t('Default language of the admin') ?>
      <select name="admin_language">
        <option value=""<?= $sel($adminLanguage, '') ?>><?= $t('Follow each browser\'s language') ?></option>
        <?php foreach (Lou\Admin\I18n::LANGUAGES as $code => $name): ?><option value="<?= $e($code) ?>" lang="<?= $e($code) ?>"<?= $sel($adminLanguage, $code) ?>><?= $e($name) ?></option><?php endforeach ?>
      </select>
    </label>
    <p class="muted"><?= $t('Used on the login page and for users who have not picked a language in their profile. Each user can choose their own under Profile.') ?></p>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save language') ?></button></p>
  </form>
<?= FoldCard::close() ?>

<?= FoldCard::open('admin-bar', $t('Admin bar on the site'), $t('A bar at the top of the live site for people signed in to the admin.'),
    $adminBar['on'] ? [$t('On'), 'ok'] : [$t('Off'), 'muted'], $adminBar['saved']) ?>
  <?php if ($adminBar['saved']): ?><div class="alert alert-ok"><?= $adminBar['on'] ? $t('The admin bar is on. Reload a page of the live site to see it.') : $t('The admin bar is off.') ?></div><?php endif ?>
  <p class="muted"><?= $t('While you are signed in, pages of the live site show a slim bar at the top with links to edit that page, to Review and to the dashboard. Visitors never see it: their pages stay exactly the same.') ?></p>
  <p class="muted"><?= $t('The bar is the Admin bar plugin: this switch enables or disables it, as Settings → Plugins does.') ?></p>
  <?php if ($adminBar['on'] && $adminBar['domain'] === null): ?>
    <p class="muted"><?= $t('The admin has its own address, so the bar shows up after you open the site with the site link at the top of the admin.') ?></p>
  <?php endif ?>
  <?php if ($adminBar['on'] && $adminBar['hidden']): ?>
    <p class="muted"><?= $t('You have hidden it for yourself.') ?> <a href="<?= $self ?>?r=profile"><?= $t('Profile') ?></a></p>
  <?php endif ?>
  <form method="post" action="<?= $self ?>?r=admin-bar" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="admin_bar" value="<?= $adminBar['on'] ? 'off' : 'on' ?>">
    <p><button class="btn<?= $adminBar['on'] ? '' : ' btn-primary' ?>" type="submit"><?= $adminBar['on'] ? $t('Turn the admin bar off') : $t('Turn the admin bar on') ?></button></p>
  </form>
  <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
    <p class="muted"><?= $t('Every admin page gives your browser a signed cookie (HttpOnly, ended by logging out, after 2 hours without admin activity, or after 12 hours). A rule in the site’s <code>.htaccess</code> sends page requests that carry it (and only a cookie of its exact shape) to <code>{file}</code>, which checks it and adds the bar to the same static page. Requests without the cookie never reach PHP, so the pages visitors get have no script, no link to the admin and nothing that names Lou. Pages with the bar are never cached.', ['file' => $endpoint . '/bar.php']) ?></p>
    <p class="muted"><?= $t('With a separate admin address, the site link at the top of the admin hands the cookie over to the site address. It is never set for a whole domain, so other subdomains (a shop or a landing page run by someone else) don’t receive it.') ?></p>
    <p class="muted"><?= $t('Behind Cloudflare or another page cache: pages with the bar are sent as <code>private, no-store</code>, but a cache set to ignore that could keep one and show it to visitors, and a cached page never shows the bar. Add a cache rule that skips the cache for requests with the <code>ebt</code> cookie, such as a Cloudflare Cache Rule <code>(http.cookie contains &quot;ebt=&quot;)</code> with “Bypass cache”, placed after any rule that caches everything.') ?></p>
    <p class="muted"><?= $t('nginx and Caddy don’t read <code>.htaccess</code>. Add these lines to the server’s configuration once; after that the switch here works without a reload.') ?></p>
    <h4>nginx</h4>
    <?= CopyField::text('bar-nginx', $adminBar['nginx'], $t('Copy {what}', ['what' => 'nginx']), $t('Copy')) ?>
    <h4>Caddy</h4>
    <?= CopyField::text('bar-caddy', $adminBar['caddy'], $t('Copy {what}', ['what' => 'Caddy']), $t('Copy')) ?>
  </details>
<?= FoldCard::close() ?>

<?= FoldCard::open('endpoint-dir', $t('Admin folder'), '<code>' . $e($endpoint . '/') . '</code>', null, $endpointSaved) ?>
  <?php if ($endpointSaved): ?><div class="alert alert-ok"><?= $t('Moved. Update your bookmark and the address in your AI assistants.') ?></div><?php endif ?>
  <p class="muted"><?= $t('The admin, the contact forms and the AI assistant connection live in this folder of the site: <code>{path}</code>.', ['path' => $endpoint . '/']) ?></p>
  <details class="fold fold-small"<?= $endpointDir === 'lou' || $endpointDir === '_lou' ? ' open' : '' ?>><summary><?= $t('Change the folder') ?></summary>
    <p class="muted"><?= $t('A neutral name such as <code>{name}</code> keeps the public site from saying which system it runs on. Moving the folder rebuilds the live site, changes the admin address and the assistant address, and makes new preview links.', ['name' => $neutralEndpointDir]) ?></p>
    <form method="post" action="<?= $self ?>?r=endpoint-dir" class="stack" data-confirm="<?= $t('Move the admin to the new folder? Your bookmark and assistant settings will need the new address.') ?>">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <label><?= $t('Folder name') ?>
        <input type="text" name="endpoint_dir" value="<?= $e($endpointDir) ?>" required pattern="[a-z0-9_][a-z0-9_\-]{1,39}" autocomplete="off" spellcheck="false">
      </label>
      <p><button class="btn" type="submit"><?= $t('Move the admin') ?></button></p>
    </form>
  </details>
<?= FoldCard::close() ?>
</div>
