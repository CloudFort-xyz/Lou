<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var Lou\Content\Taxonomy $taxonomy */
$tid = $taxonomy->id;
$parentSelect = static function (string $name, ?string $current, string $self) use ($rows, $e, $t, $languages): string {
    $out = '<select name="' . $e($name) . '"><option value="">' . $t('— none —') . '</option>';
    foreach ($rows as $r) {
        if ($r['id'] === $self) {
            continue;
        }
        $out .= '<option value="' . $e($r['id']) . '"' . ($r['id'] === $current ? ' selected' : '') . '>' . $e(reset($r['names']) ?: $r['id']) . '</option>';
    }
    return $out . '</select>';
};
?>
<div class="page-head">
  <h1><?= $e($label) ?></h1>
  <?php if ($back !== '' && isset($usedBy[$back])): ?><a href="<?= $self ?>?r=entries&amp;collection=<?= $e($back) ?>">← <?= $e($usedBy[$back]) ?></a><?php endif ?>
  <span class="muted"><?= $t('{n} term|{n} terms', ['n' => count($rows)]) ?></span>
</div>
<p class="lead muted"><?= $t('Terms group entries, like categories or tags. Each name is shown on the site in its language.') ?><?php if ($usedBy): ?> <?= $t('Used by: {names}.', ['names' => implode(', ', $usedBy)]) ?><?php endif ?></p>

<form method="post" action="<?= $self ?>?r=terms" class="widget settings-section">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="taxonomy" value="<?= $e($tid) ?>">
  <table class="table terms-table">
    <thead><tr>
      <?php foreach ($languages as $l): ?><th><?= $t('Name') ?><?= count($languages) > 1 ? ' (' . $e(strtoupper($l)) . ')' : '' ?></th><?php endforeach ?>
      <?php if ($taxonomy->nested): ?><th><?= $t('Parent') ?></th><?php endif ?>
      <th><?= $t('Entries') ?></th>
      <?php if ($canDelete): ?><th><?= $t('Delete') ?></th><?php endif ?>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <?php foreach ($languages as $l): ?>
          <td>
            <?php if ($canEdit): ?>
              <input name="t[<?= $e($r['id']) ?>][name][<?= $e($l) ?>]" value="<?= $e($r['names'][$l] ?? '') ?>" aria-label="<?= $t('Name') ?> <?= $e(strtoupper($l)) ?>" placeholder="<?= isset($r['names'][$l]) ? '' : $t('missing translation') ?>">
              <details class="fold fold-small"><summary><?= $t('Web address') ?></summary><input name="t[<?= $e($r['id']) ?>][slug][<?= $e($l) ?>]" value="<?= $e($r['slugs'][$l] ?? '') ?>" pattern="[a-z0-9]+(-[a-z0-9]+)*" aria-label="<?= $t('Web address') ?> <?= $e(strtoupper($l)) ?>"></details>
            <?php else: ?>
              <?= $e($r['names'][$l] ?? '–') ?>
            <?php endif ?>
          </td>
        <?php endforeach ?>
        <?php if ($taxonomy->nested): ?><td><?= $canEdit ? $parentSelect("t[{$r['id']}][parent]", $r['parent'], $r['id']) : $e((string) $r['parent']) ?></td><?php endif ?>
        <td><?= (int) $r['count'] ?></td>
        <?php if ($canDelete): ?><td><label class="check"><input type="checkbox" name="delete[<?= $e($r['id']) ?>]" value="1" aria-label="<?= $t('Delete') ?>"></label></td><?php endif ?>
      </tr>
    <?php endforeach ?>
    <?php if ($canEdit): ?>
      <tr class="add-row">
        <?php foreach ($languages as $l): ?><td><input name="add[name][<?= $e($l) ?>]" placeholder="<?= $t('New term') ?><?= count($languages) > 1 ? ' (' . $e(strtoupper($l)) . ')' : '' ?>"></td><?php endforeach ?>
        <?php if ($taxonomy->nested): ?><td><?= $parentSelect('add[parent]', null, '') ?></td><?php endif ?>
        <td></td><?php if ($canDelete): ?><td></td><?php endif ?>
      </tr>
    <?php endif ?>
    </tbody>
  </table>
  <?php if ($canEdit): ?>
    <p class="muted"><?= $t('Deleting a term takes it off every entry that has it. Saving puts the changes in your draft.') ?></p>
    <p><button class="btn btn-primary" type="submit"><?= $t('Save terms') ?></button></p>
  <?php else: ?>
    <p class="muted"><?= $t('Only editors and administrators can change these terms.') ?></p>
  <?php endif ?>
</form>
