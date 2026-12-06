<?php
/**
 * The manual order of a collection's entries: a list to rearrange (drag, or the ↑/↓ buttons from admin.js) and a
 * save button. Include with $reorder = ['collection' => id, 'entries' => [id => title], 'page' => ?id, 'lang' => ?lang].
 */
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
?>
<form method="post" action="<?= $self ?>?r=entry-order" class="reorder">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="collection" value="<?= $e($reorder['collection']) ?>">
  <?php if (!empty($reorder['page'])): ?>
    <input type="hidden" name="page" value="<?= $e($reorder['page']) ?>">
    <input type="hidden" name="lang" value="<?= $e((string) ($reorder['lang'] ?? '')) ?>">
  <?php endif ?>
  <ol class="reorder-list" data-reorder>
    <?php foreach ($reorder['entries'] as $id => $title): ?>
      <li draggable="true"><input type="hidden" name="ids[]" value="<?= $e((string) $id) ?>"><span class="reorder-title"><?= $e($title) ?></span></li>
    <?php endforeach ?>
  </ol>
  <p class="muted small"><?= $t('Drag the entries, or use the arrows. New entries are added at the end.') ?></p>
  <button class="btn btn-primary" type="submit"><?= $t('Save order') ?></button>
</form>
