<?php
/** Settings → Plugins → Remove (Lou\Admin\Routes\PluginRoutes). */
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var Lou\Plugin\Manifest $m */
/** @var array{tables: list<string>, var: list<string>} $data */
?>
<div class="page-head"><h1><?= $t('Remove {name}', ['name' => $m->name]) ?></h1></div>
<section class="widget settings-section">
  <p><?= $t('Removing deletes the plugin\'s files from the server. You can install it again later from Settings → Plugins.') ?></p>
  <form method="post" action="<?= $self ?>?r=plugin-remove" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($m->id) ?>">
    <ul class="choices">
      <li><label class="choice"><input type="radio" name="data" value="keep" checked> <span><strong><?= $t('Keep its data') ?></strong><br>
        <span class="muted"><?= $t('Its settings and what it stored stay, so installing it again picks up where it left off.') ?></span></span></label></li>
      <li><label class="choice"><input type="radio" name="data" value="delete"> <span><strong><?= $t('Delete its data too') ?></strong><br>
        <span class="muted"><?= $data['tables'] ? $t('Also deletes its settings and everything in {tables}. This can\'t be undone.', ['tables' => implode(', ', $data['tables'])]) : $t('Also deletes its settings. This can\'t be undone.') ?></span></span></label></li>
    </ul>
    <label class="choice"><input type="checkbox" name="backup" value="1" checked> <?= $t('Make a backup first') ?></label>
    <p><button class="btn btn-danger" type="submit" data-confirm="<?= $t('Remove {name}?', ['name' => $m->name]) ?>"><?= $t('Remove {name}', ['name' => $m->name]) ?></button>
      <a class="btn btn-link" href="<?= $self ?>?r=plugins"><?= $t('Cancel') ?></a></p>
  </form>
</section>
