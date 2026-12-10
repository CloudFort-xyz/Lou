<?php
/** Settings → Plugins (Lou\Admin\Routes\PluginRoutes). */
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var callable $time */
/** @var array<string, array{m: Lou\Plugin\Manifest, enabled: bool, problem: ?string, usage: list<string>, data: array{tables: list<string>, var: list<string>}, menu: list<string>}> $rows */
/** @var array<string, array<string, mixed>> $available */
/** @var array<string, string> $updates */
$csrfField = '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">';
?>
<?php if ($localAllowed): ?>
  <div class="notice notice-warn"><strong><?= $t('Local plugins are allowed on this server.') ?></strong>
    <?= $t('Anyone with an admin login can upload a plugin that runs code on the server. Switch it off in {!file} when you don\'t need it.', ['file' => '<code>.env.php</code>']) ?></div>
<?php endif ?>
<div class="page-head"><h1><?= $t('Plugins') ?></h1></div>
<p class="lead"><?= $t('Plugins add features that not every site needs. A disabled plugin adds nothing to the public site: no page, no address, no code that runs.') ?></p>

<?php require __DIR__ . '/_deprecations.php' ?>

<section class="widget settings-section">
  <h2><?= $t('Installed') ?></h2>
  <?php if (!$rows): ?>
    <p class="muted"><?= $t('No plugins are installed.') ?></p>
  <?php else: ?>
  <table class="table list table-stack">
    <thead><tr><th><?= $t('Plugin') ?></th><th><?= $t('Status') ?></th><th><span class="sr"><?= $t('Actions') ?></span></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $id => $row): $m = $row['m']; ?>
      <tr><td><strong><?= $e($m->name) ?></strong> <span class="muted"><?= $e($m->version) ?></span>
          <?php if (!$m->official): ?> <span class="badge badge-warn"><?= $t('Not from Lou') ?></span><?php endif ?>
          <?php if (isset($updates[$id])): ?> <span class="badge badge-new"><?= $t('{version} available', ['version' => $updates[$id]]) ?></span><?php endif ?>
          <?php if ($m->summary !== ''): ?><br><?= $e($m->summary) ?><?php endif ?>
          <?php if ($row['problem'] !== null): ?><br><span class="badge badge-warn"><?= $t('Not working') ?></span> <small><?= $e($row['problem']) ?></small><?php endif ?>
          <?php if ($row['enabled']): ?>
            <br><small class="muted"><?= $row['usage'] ? $t('Used in: {files}', ['files' => implode(', ', $row['usage'])]) : $t('Not used by the site.') ?></small>
          <?php endif ?>
          <details class="fold fold-small"><summary><?= $t('Details') ?></summary>
            <dl class="dl">
              <dt><?= $t('Adds to the public site') ?></dt>
              <dd><?php if ($m->exposes['public_endpoints']): ?><?= $t('An address that accepts what visitors send:') ?> <?php foreach ($m->exposes['public_endpoints'] as $ep): ?><code><?= $e($endpoint . '/' . $ep) ?></code> <?php endforeach ?><?php else: ?><?= $t('No public address') ?><?php endif ?></dd>
              <dt><?= $t('Visitor data') ?></dt><dd><?= $m->exposes['stores_visitor_data'] ? $t('Stores what visitors send') : $t('None') ?></dd>
              <?php if ($m->exposes['outside_services']): ?><dt><?= $t('Outside services') ?></dt><dd><?= $e(implode('; ', $m->exposes['outside_services'])) ?></dd><?php endif ?>
              <?php if ($row['menu']): ?><dt><?= $t('Adds to the admin') ?></dt><dd><?= $e(implode(', ', $row['menu'])) ?></dd><?php endif ?>
              <?php if ($row['data']['tables']): ?><dt><?= $t('Database') ?></dt><dd><?php foreach ($row['data']['tables'] as $tb): ?><code><?= $e($tb) ?></code> <?php endforeach ?></dd><?php endif ?>
              <dt><?= $t('Signed') ?></dt><dd><?= $m->official ? $t('Yes, by Lou') : $t('No: a local plugin, installed by someone with access to this server') ?></dd>
              <dt><?= $t('Needs Lou') ?></dt><dd><code><?= $e($m->lou) ?></code></dd>
            </dl>
          </details></td>
        <td><?= $row['enabled'] ? '<span class="badge">' . $t('Enabled') . '</span>' : '<span class="badge badge-muted">' . $t('Disabled') . '</span>' ?></td>
        <td class="cell-actions"><div class="plugin-actions">
          <?php if ($row['enabled']): ?>
            <form method="post" action="<?= $self ?>?r=plugin-disable" class="inline"><?= $csrfField ?><input type="hidden" name="id" value="<?= $e($id) ?>">
              <button class="btn" type="submit"><?= $t('Disable') ?></button></form>
          <?php else: ?>
            <form method="post" action="<?= $self ?>?r=plugin-enable" class="inline"><?= $csrfField ?><input type="hidden" name="id" value="<?= $e($id) ?>">
              <button class="btn btn-primary" type="submit"><?= $t('Enable') ?></button></form>
          <?php endif ?>
          <?php if (isset($updates[$id])): ?>
            <form method="post" action="<?= $self ?>?r=plugin-install" class="inline"><?= $csrfField ?><input type="hidden" name="id" value="<?= $e($id) ?>">
              <button class="btn btn-primary" type="submit"><?= $t('Update') ?></button></form>
          <?php elseif (!$row['enabled']): ?>
            <a class="btn btn-danger" href="<?= $self ?>?r=plugin-remove&amp;id=<?= $e(rawurlencode($id)) ?>"><?= $t('Remove') ?></a>
          <?php endif ?>
        </div></td></tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <p class="muted"><?= $t('Enabling or disabling a plugin rebuilds the live site straight away. A plugin has to be disabled before it can be removed.') ?></p>
  <?php endif ?>
  <?php foreach ($folderProblems as $folder => $why): ?>
    <p class="notice notice-warn"><code><?= $e($folder) ?></code>: <?= $e($why) ?></p>
  <?php endforeach ?>
</section>

<section class="widget settings-section">
  <h2><?= $t('Add a plugin') ?></h2>
  <p class="muted"><?= $t('Official plugins from Lou, checked against Lou\'s signature before they are installed. A new plugin is installed disabled.') ?>
    <?= $checkedAt !== null ? $t('List from {!time}.', ['time' => $time($checkedAt)]) : '' ?></p>
  <?php if ($available): ?>
  <table class="table list table-stack">
    <thead><tr><th><?= $t('Plugin') ?></th><th><?= $t('Adds') ?></th><th><span class="sr"><?= $t('Actions') ?></span></th></tr></thead>
    <tbody>
    <?php foreach ($available as $id => $p): ?>
      <tr><td><strong><?= $e((string) ($p['name'] ?? $id)) ?></strong> <span class="muted"><?= $e((string) $p['version']) ?></span>
          <?php if (($p['summary'] ?? '') !== ''): ?><br><?= $e((string) $p['summary']) ?><?php endif ?></td>
        <td><small><?= !empty($p['exposes']['stores_visitor_data']) ? $t('Stores what visitors send') : (!empty($p['exposes']['public_endpoints']) ? $t('A public address') : $t('Admin features')) ?></small></td>
        <td class="cell-actions"><div class="plugin-actions">
          <form method="post" action="<?= $self ?>?r=plugin-install" class="inline"><?= $csrfField ?><input type="hidden" name="id" value="<?= $e((string) $id) ?>">
            <button class="btn" type="submit"><?= $t('Install') ?></button></form>
          <form method="post" action="<?= $self ?>?r=plugin-install" class="inline"><?= $csrfField ?><input type="hidden" name="id" value="<?= $e((string) $id) ?>"><input type="hidden" name="enable" value="1">
            <button class="btn btn-primary" type="submit"><?= $t('Install and enable') ?></button></form>
        </div></td></tr>
    <?php endforeach ?>
    </tbody>
  </table>
  <?php elseif ($checkedAt !== null): ?>
    <p><?= $t('Every official plugin is installed.') ?></p>
  <?php endif ?>
  <form method="post" action="<?= $self ?>?r=plugin-check" class="inline"><?= $csrfField ?>
    <button class="btn" type="submit"><?= $t('Check for plugins') ?></button></form>

  <details class="fold fold-small"><summary><?= $t('Upload a plugin zip instead') ?></summary>
    <form method="post" action="<?= $self ?>?r=plugin-upload" enctype="multipart/form-data" class="stack"><?= $csrfField ?>
      <p><?= $t('For a server that can\'t reach GitHub, or a plugin you already have as a zip.') ?></p>
      <label><?= $t('Plugin zip') ?> <input type="file" name="plugin" accept=".zip" required></label>
      <?php if ($localAllowed): ?>
        <p class="muted"><small><?= $t('For a plugin not made by Lou, type your password again. It runs code on the server, so only install plugins you trust.') ?></small></p>
        <label><?= $t('Your password') ?> <input type="password" name="password" autocomplete="current-password"></label>
        <?php if ($hasTotp): ?><label><?= $t('Two-step code') ?> <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code"></label><?php endif ?>
      <?php endif ?>
      <p><button class="btn" type="submit"><?= $t('Upload') ?></button></p>
      <p class="muted"><small><?= $t('Official plugin zips must carry Lou\'s signature. Plugins not made by Lou can only be added when local plugins are switched on in {!file} ({!line}) by someone with access to the server\'s files.', ['file' => '<code>.env.php</code>', 'line' => '<code>' . $e("'local_plugins' => true") . '</code>']) ?></small></p>
    </form>
  </details>
</section>
