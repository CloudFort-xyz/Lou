<?php
/**
 * Editor and entry forms: who else is on this page now or has unsubmitted changes here ($presence from presence()).
 * admin.js pings every $presence['ping'] seconds while the tab is open and rewrites the list; hidden while nobody else is on it.
 * It never blocks editing: everyone works in their own draft.
 */
if (!empty($presence)): ?>
<div class="presence" data-presence data-page="<?= $e($presence['page']) ?>" data-lang="<?= $e($presence['lang']) ?>" data-ping="<?= (int) $presence['ping'] ?>" data-tab="<?= $e($presence['tab']) ?>" role="status" aria-live="polite"<?= $presence['lines'] === [] ? ' hidden' : '' ?>>
  <p class="presence-title"><span class="presence-icon" aria-hidden="true">!</span> <?= $t('Someone else is working on this page') ?></p>
  <ul class="presence-lines"><?php foreach ($presence['lines'] as $line): ?><li><?= $e($line) ?></li><?php endforeach ?></ul>
  <p class="small"><?= $t('You can still edit: your changes stay in your own draft. If you both change the same text, whoever submits second chooses which version to keep.') ?></p>
</div>
<?php endif ?>
