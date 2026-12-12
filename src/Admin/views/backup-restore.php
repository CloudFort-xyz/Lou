<h1><?= $t('Restore a backup') ?></h1>
<p class="lead muted"><?= $t('The site part of a backup goes to Review first: nothing goes live until you publish it. The current state is backed up before anything changes.') ?></p>
<form method="post" action="<?= $self ?>?r=restore" enctype="multipart/form-data" class="stack" data-confirm="<?= $t('Put this backup on Review? Nothing goes live until you publish it. (The current state is backed up first.)') ?>">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <?= Lou\Admin\FileDrop::html($t('Backup file'), $t('Drop the file here, or choose it.'), $t('Choose file'), ['name' => 'backup', 'accept' => '.zip', 'required' => true]) ?>
  <label><?= $t('Password') ?> <small class="muted"><?= $t('(only for encrypted backups)') ?></small> <input type="password" name="password" autocomplete="off"></label>
  <input type="hidden" name="parts_chosen" value="1">
  <fieldset class="plain"><legend><?= $t('What to restore') ?></legend>
    <small class="muted"><?= $t('Anything you untick, or that the backup doesn’t hold, stays as it is now.') ?></small>
    <ul class="choices">
      <?php foreach ($parts as $part => [$name, $about]): ?>
      <li><label class="choice"><input type="checkbox" name="parts[]" value="<?= $e($part) ?>" checked> <span><strong><?= $e($name) ?></strong><br><small class="muted"><?= $e($about) ?></small></span></label></li>
      <?php endforeach ?>
    </ul>
  </fieldset>
  <button class="btn btn-danger" type="submit"><?= $t('Restore') ?></button>
</form>
