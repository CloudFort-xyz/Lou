<?php
/**
 * The badge of a page or entry that isn't live: hidden, only with the link, or hidden because its parent is.
 * Needs $vis (effective) and $own (its own setting).
 * @var Lou\Admin\I18n $t
 */
?>
<?php if ($vis === 'hidden'): ?>
  <span class="badge badge-warn" title="<?= $t('Not on the live site. It stays here and can be shown again.') ?>"><?= $own === 'hidden' ? $t('Hidden') : $t('Hidden with its parent') ?></span>
<?php elseif ($vis === 'unlisted'): ?>
  <span class="badge badge-muted" title="<?= $t('On the site for anyone with the link, but not in the menu, lists, search or the sitemap.') ?>"><?= $own === 'unlisted' ? $t('Only with the link') : $t('Only with the link, like its parent') ?></span>
<?php endif ?>
