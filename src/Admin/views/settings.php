<?php
/** @var callable $e */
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
