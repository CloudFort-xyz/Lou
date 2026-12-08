<?php
/**
 * Editor and entry forms: who else is on this page now or has unsubmitted changes here ($presence from presence()).
 * admin.js pings every $presence['ping'] seconds while the tab is open and rewrites the list; hidden while nobody else is on it.
 * It never blocks editing: everyone works in their own draft.
 */
if (!empty($presence)): ?>
<div class="notice notice-info presence" data-presence data-page="<?= $e($presence['page']) ?>" data-lang="<?= $e($presence['lang']) ?>" data-ping="<?= (int) $presence['ping'] ?>" data-tab="<?= $e($presence['tab']) ?>" role="status" aria-live="polite"<?= $presence['lines'] === [] ? ' hidden' : '' ?>>
  <ul class="presence-lines"><?php foreach ($presence['lines'] as $line): ?><li><?= $e($line) ?></li><?php endforeach ?></ul>
  <p class="muted small"><?= $t('You can still edit: your changes stay in your own draft. If you both change this page, whoever submits second chooses which version to keep.') ?></p>
</div>
<?php endif ?>
