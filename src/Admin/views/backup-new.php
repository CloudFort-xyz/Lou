<?php
$kb = static fn (int $bytes): string => $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : number_format(max(1, (int) round($bytes / 1024))) . ' KB';
?>
<h1><?= $t('Create backup') ?></h1>
<p class="lead muted"><?= $t('Choose what goes into the .zip. Passwords and API keys are never included.') ?></p>
<form method="post" action="<?= $self ?>?r=backup" class="stack">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="parts_chosen" value="1">
  <fieldset class="plain"><legend><?= $t('What to include') ?></legend>
  <ul class="choices">
    <?php foreach ($partSizes as $part => $bytes): ?>
    <li><label class="choice"><input type="checkbox" name="parts[]" value="<?= $e($part) ?>"<?= in_array($part, $defaults, true) ? ' checked' : '' ?>>
      <span><strong><?= $e($parts[$part][0]) ?></strong> <small class="muted"><?= $e($kb($bytes)) ?></small><br><small class="muted"><?= $e($parts[$part][1]) ?></small></span></label></li>
    <?php endforeach ?>
  </ul>
  </fieldset>
  <button class="btn btn-primary" type="submit"><?= $t('Start backup now') ?></button>
</form>
