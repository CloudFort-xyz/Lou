<?php
/** @var callable $e */
/** @var list<array{path: string, fields: ?list<array{path: string, base: mixed, theirs: mixed, mine: mixed}>}> $conflicts */
use Lou\Content\ChangeList;
$plain = $t->plain(...);
$show = static fn (mixed $v): string => ChangeList::valueText($v, $plain) ?? $plain('(removed)');
?>
<div class="card conflict">
  <h1><?= $t('Someone else changed the same thing') ?></h1>
  <p><?= $t('Since you started editing, someone else submitted a different version of the same things. Everything else you both changed is already combined. Choose which version to keep:') ?></p>
  <form method="post" action="<?= $self ?>?r=submit" class="stack">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="summary" value="<?= $e($summary) ?>">
    <?php foreach ($conflicts as $c): $file = $c['path']; ?>
      <section class="conflict-file">
        <h2><?= $e($c['label'] ?? ChangeList::label($file, null, $plain)) ?></h2>
        <?php if ($c['fields'] !== null): foreach ($c['fields'] as $f): ?>
          <fieldset class="conflict-choice">
            <legend><?= $e(ChangeList::fieldLabel($file, $f['path'], $plain)) ?></legend>
            <label class="check"><input type="radio" name="choice[<?= $e($file) ?>][<?= $e($f['path']) ?>]" value="theirs" required> <span><strong><?= $t('Theirs') ?>:</strong> <?= $e($show($f['theirs'])) ?></span></label>
            <label class="check"><input type="radio" name="choice[<?= $e($file) ?>][<?= $e($f['path']) ?>]" value="mine"> <span><strong><?= $t('Yours') ?>:</strong> <?= $e($show($f['mine'])) ?></span></label>
          </fieldset>
        <?php endforeach; else: ?>
          <fieldset class="conflict-choice">
            <legend><?= $t('The whole file') ?></legend>
            <label class="check"><input type="radio" name="choice[<?= $e($file) ?>]" value="theirs" required> <span><?= $t('Keep their version') ?></span></label>
            <label class="check"><input type="radio" name="choice[<?= $e($file) ?>]" value="mine"> <span><?= $t('Use mine instead') ?></span></label>
          </fieldset>
        <?php endif ?>
      </section>
    <?php endforeach ?>
    <div class="actions"><button class="btn btn-primary" type="submit"><?= $t('Submit with these choices') ?></button></div>
  </form>
  <div class="actions conflict-all">
    <form method="post" action="<?= $self ?>?r=submit" class="inline">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="summary" value="<?= $e($summary) ?>">
      <button class="btn" type="submit" name="all" value="theirs"><?= $t('Keep all of theirs') ?></button>
    </form>
    <form method="post" action="<?= $self ?>?r=submit" class="inline" data-confirm="<?= $t('Replace their version of all of these with yours?') ?>">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="summary" value="<?= $e($summary) ?>">
      <button class="btn btn-danger" type="submit" name="all" value="mine"><?= $t('Use all of mine') ?></button>
    </form>
  </div>
  <details class="fold fold-small"><summary><?= $t('Technical details') ?></summary>
    <ul class="small"><?php foreach ($conflicts as $c): ?><li><code><?= $e($c['path']) ?></code><?php if ($c['fields'] !== null): ?>: <?= $e(implode(', ', array_column($c['fields'], 'path'))) ?><?php endif ?></li><?php endforeach ?></ul>
  </details>
  <p><a href="<?= $self ?>?r=review"><?= $t('Back to review') ?></a></p>
</div>
