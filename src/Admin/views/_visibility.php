<?php
/**
 * The one-click Hide / Show button of a page or entry row (Visibility), and its badge when it isn't live.
 * Needs $vis (effective visibility), $own (its own setting), $vid (page or entry id) and $back (hidden inputs:
 * where to return, see PageRoutes::rPostVisibility). Goes to the person's draft like any edit.
 * @var callable $e
 * @var Lou\Admin\I18n $t
 */
$visBack = '';
foreach ($back as $k => $v) {
    $visBack .= '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">';
}
?>
<?php if ($own === 'hidden'): ?>
  <form class="inline" method="post" action="<?= $self ?>?r=visibility"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($vid) ?>"><input type="hidden" name="visibility" value="live"><?= $visBack ?><button class="link" type="submit"><?= $t('Show on the site') ?></button></form>
<?php elseif ($vis !== 'hidden'): ?>
  <form class="inline" method="post" action="<?= $self ?>?r=visibility"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($vid) ?>"><input type="hidden" name="visibility" value="hidden"><?= $visBack ?><button class="link" type="submit" title="<?= $t('Takes it off the site but keeps it here, so it can be shown again with one click.') ?>"><?= $t('Hide') ?></button></form>
  <?php if ($own === 'unlisted'): ?>
  <form class="inline" method="post" action="<?= $self ?>?r=visibility"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="id" value="<?= $e($vid) ?>"><input type="hidden" name="visibility" value="live"><?= $visBack ?><button class="link" type="submit"><?= $t('List it again') ?></button></form>
  <?php endif ?>
<?php endif ?>
