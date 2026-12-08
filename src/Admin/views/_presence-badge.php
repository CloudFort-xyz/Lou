<?php
/** Pages and entry lists: who else works on this page ($presence[$pid] from presenceMarkers()). Needs $presence, $pid. */
if (!empty($presence[$pid])): $pm = $presence[$pid]; ?>
<span class="badge badge-warn badge-busy" title="<?= $e(implode(' ', $pm['lines'])) ?>"><span aria-hidden="true">✎</span> <?= $t('Also on it: {names}', ['names' => $pm['names']]) ?></span>
<?php endif ?>
