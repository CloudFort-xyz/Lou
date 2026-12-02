<?php
/** The "for how long" choice when MCP is turned on. Needs $durationField (a unique id). */
/** @var Lou\Admin\I18n $t */
$durations = ['1h' => $t('1 hour'), '4h' => $t('4 hours'), '1d' => $t('1 day'), '7d' => $t('7 days'), 'forever' => $t('until I turn it off')];
?>
<label class="check" for="<?= $durationField ?>"><?= $t('Keep it on for') ?>
  <select name="duration" id="<?= $durationField ?>">
    <?php foreach ($durations as $value => $label): ?>
      <option value="<?= $value ?>"<?= $value === '1h' ? ' selected' : '' ?>><?= $label ?></option>
    <?php endforeach ?>
  </select>
</label>
