<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var Lou\Content\Collection $collection */
$live = rtrim((string) ($baseUrl ?? ''), '/');
$cid = $collection->id;
$link = static fn (array $params): string => $self . '?' . http_build_query(array_filter($params + ['r' => 'entries', 'collection' => $cid], fn ($v) => $v !== '' && $v !== null), '', '&amp;', PHP_QUERY_RFC3986);
$current = ['lang' => $lang, 'term' => $term, 'q' => $q, 'tab' => $tab];
$all = array_sum($counts);
$typeNames = [
    'text' => $t->plain('Short text'), 'textarea' => $t->plain('Longer text'), 'rich' => $t->plain('Formatted text'), 'number' => $t->plain('Number'),
    'date' => $t->plain('Date'), 'datetime' => $t->plain('Date and time'), 'boolean' => $t->plain('Yes or no'), 'select' => $t->plain('Choice'),
    'image' => $t->plain('Image'), 'gallery' => $t->plain('Images'), 'link' => $t->plain('Link'), 'url' => $t->plain('Web address'),
    'email' => $t->plain('Email address'), 'entry' => $t->plain('Link to an entry'), 'list' => $t->plain('Repeating rows'), 'group' => $t->plain('Group of fields'),
    'video' => $t->plain('Video'), 'file' => $t->plain('File to download'), 'oembed' => $t->plain('Embedded video or audio'), 'html' => $t->plain('HTML'),
];
?>
<div class="page-head">
  <h1><?= $e($label) ?></h1>
  <a class="btn btn-primary" href="<?= $self ?>?r=entry&amp;collection=<?= $e($cid) ?>&amp;new=1&amp;lang=<?= $e($lang) ?>"><?= $t('Add new') ?></a>
  <span class="muted"><?= $t('{n} entry|{n} entries', ['n' => $all]) ?></span>
</div>
<?php if ($siteError): ?><p class="notice notice-warn"><?= $t('The site can\'t be built with your draft right now:') ?> <?= $e($siteError) ?></p><?php endif ?>

<form method="get" action="<?= $self ?>" class="entry-filters">
  <input type="hidden" name="r" value="entries">
  <input type="hidden" name="collection" value="<?= $e($cid) ?>">
  <?php if (count($languages) > 1): ?>
  <label><?= $t('Language') ?> <select name="lang"><?php foreach ($languages as $l): ?><option value="<?= $e($l) ?>"<?= $l === $lang ? ' selected' : '' ?>><?= $e(strtoupper($l)) ?></option><?php endforeach ?></select></label>
  <?php endif ?>
  <?php if ($terms): ?>
  <label><?= $t('Show') ?> <select name="term">
    <option value=""><?= $t('All entries') ?></option>
    <?php foreach ($terms as $tid => $tx): ?><optgroup label="<?= $e($tx['label']) ?>"><?php foreach ($tx['terms'] as $tm): ?><option value="<?= $e("$tid:{$tm->id}") ?>"<?= $term === "$tid:{$tm->id}" ? ' selected' : '' ?>><?= $e($tm->name) ?></option><?php endforeach ?></optgroup><?php endforeach ?>
  </select></label>
  <?php endif ?>
  <label><?= $t('Search') ?> <input type="search" name="q" value="<?= $e($q) ?>"></label>
  <?php if ($tab !== ''): ?><input type="hidden" name="tab" value="<?= $e($tab) ?>"><?php endif ?>
  <button class="btn" type="submit"><?= $t('Filter') ?></button>
</form>

<?php if ($counts['hidden'] + $counts['unlisted'] > 0 || $tab !== ''): ?>
<nav class="tabs entry-tabs" aria-label="<?= $t('Show') ?>">
  <a href="<?= $link(['tab' => ''] + $current) ?>"<?= $tab === '' ? ' aria-current="page"' : '' ?>><?= $t('All ({n})', ['n' => $all]) ?></a>
  <a href="<?= $link(['tab' => 'live'] + $current) ?>"<?= $tab === 'live' ? ' aria-current="page"' : '' ?>><?= $t('Live ({n})', ['n' => $counts['live']]) ?></a>
  <?php if ($counts['unlisted'] > 0 || $tab === 'unlisted'): ?><a href="<?= $link(['tab' => 'unlisted'] + $current) ?>"<?= $tab === 'unlisted' ? ' aria-current="page"' : '' ?>><?= $t('Only with the link ({n})', ['n' => $counts['unlisted']]) ?></a><?php endif ?>
  <a href="<?= $link(['tab' => 'hidden'] + $current) ?>"<?= $tab === 'hidden' ? ' aria-current="page"' : '' ?>><?= $t('Hidden ({n})', ['n' => $counts['hidden']]) ?></a>
</nav>
<?php endif ?>

<?php if ($rows === []): ?>
  <p class="muted"><?= $all === 0 && $term === '' && $q === '' ? $t('No entries yet. Add one, or ask your assistant to add some.') : $t('No entries match.') ?></p>
<?php else: ?>
<form id="bulk" method="post" action="<?= $self ?>?r=visibility" class="bulk-bar">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="back" value="entries"><input type="hidden" name="collection" value="<?= $e($cid) ?>"><input type="hidden" name="tab" value="<?= $e($tab) ?>">
  <span class="muted"><?= $t('With the ticked entries:') ?></span>
  <button class="btn btn-small" type="submit" name="visibility" value="hidden"><?= $t('Hide') ?></button>
  <button class="btn btn-small" type="submit" name="visibility" value="live"><?= $t('Show on the site') ?></button>
</form>
<table class="table list">
  <thead><tr><th class="col-check"><span class="visually-hidden"><?= $t('Select') ?></span></th><th><?= $t('Title') ?></th><?php if ($sortField): ?><th><?= $e($sortLabel) ?></th><?php endif ?><?php if ($terms): ?><th><?= $t('Terms') ?></th><?php endif ?><?php if (count($languages) > 1): ?><th><?= $t('Languages') ?></th><?php endif ?><th><?= $t('Status') ?></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): $m = $r['main']; $vis = $r['visibility']; $own = $r['own']; $form = $self . '?r=entry&amp;collection=' . $e($cid) . '&amp;id=' . $e($r['id']) . '&amp;lang=' . $e($m->lang); ?>
    <tr>
      <td class="col-check"><input type="checkbox" name="ids[]" value="<?= $e("$cid/{$r['id']}") ?>" form="bulk" aria-label="<?= $t('Select “{title}”', ['title' => $m->title]) ?>"></td>
      <td>
        <a class="row-title" href="<?= $form ?>"><?= $e($m->title) ?></a>
        <?php $pid = "$cid/{$r['id']}"; require __DIR__ . '/_presence-badge.php' ?>
        <div class="row-actions">
          <a href="<?= $form ?>"><?= $t('Edit') ?></a>
          <?php if ($r['url'] !== null): ?>
            <a href="<?= $self ?>?r=edit&amp;page=<?= $e("$cid/{$r['id']}") ?>&amp;lang=<?= $e($m->lang) ?>"><?= $t('Edit on the page') ?></a>
            <?php if (!$r['new'] && $vis !== 'hidden'): ?><a href="<?= $e($live . $r['url']) ?>" target="_blank" rel="noopener"><?= $t('View live') ?></a><?php endif ?>
          <?php endif ?>
          <?php $vid = "$cid/{$r['id']}"; $back = ['back' => 'entries', 'collection' => $cid, 'tab' => $tab]; require __DIR__ . '/_visibility.php' ?>
          <form class="inline" method="post" action="<?= $self ?>?r=entry-duplicate"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="collection" value="<?= $e($cid) ?>"><input type="hidden" name="id" value="<?= $e($r['id']) ?>"><button class="link" type="submit"><?= $t('Duplicate') ?></button></form>
          <form class="inline" method="post" action="<?= $self ?>?r=entry-delete"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="collection" value="<?= $e($cid) ?>"><input type="hidden" name="id" value="<?= $e($r['id']) ?>"><button class="link link-danger" type="submit" data-confirm="<?= $t('Delete “{title}” in every language? It disappears from the site when your changes are published. To take it off the site for now and keep it, use Hide instead.', ['title' => $m->title]) ?>"><?= $t('Delete') ?></button></form>
        </div>
      </td>
      <?php if ($sortField): ?><td><?= $e(is_scalar($r['sort']) ? (string) $r['sort'] : '') ?></td><?php endif ?>
      <?php if ($terms): ?><td><?php foreach ($m->terms as $tid => $ids): foreach ($ids as $tmid): $tm = $terms[$tid]['terms'][$tmid] ?? null; if ($tm): ?><a class="badge badge-muted" href="<?= $link(['term' => "$tid:$tmid", 'lang' => $lang]) ?>"><?= $e($tm->name) ?></a> <?php endif; endforeach; endforeach ?></td><?php endif ?>
      <?php if (count($languages) > 1): ?><td><?php foreach ($languages as $l): ?><?php if (isset($r['translations'][$l])): ?><span class="badge badge-muted"><?= $e(strtoupper($l)) ?></span> <?php else: ?><a class="badge badge-warn" href="<?= $self ?>?r=entry&amp;collection=<?= $e($cid) ?>&amp;id=<?= $e($r['id']) ?>&amp;lang=<?= $e($l) ?>" title="<?= $t('Add this language') ?>"><?= $e(strtoupper($l)) ?> +</a> <?php endif ?><?php endforeach ?></td><?php endif ?>
      <td><?= match ($r['state']) {
          'draft'   => '<span class="badge badge-warn">' . $t('In your draft') . '</span>',
          'staging' => '<span class="badge badge-warn">' . $t('Waiting for review') . '</span>',
          default   => $r['new'] ? '<span class="badge badge-muted">' . $t('Not published yet') . '</span>' : ($r['visibility'] === 'live' ? '<span class="badge">' . $t('Live') . '</span>' : ''),
      } ?>
      <?php require __DIR__ . '/_visibility-badge.php' ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php if ($pages > 1): ?>
<nav class="filters" aria-label="<?= $t('Pages') ?>">
  <?php for ($n = 1; $n <= $pages; $n++): ?><a href="<?= $link($current + ['p' => $n]) ?>"<?= $n === $pageNo ? ' aria-current="page"' : '' ?>><?= $n ?></a><?php endfor ?>
</nav>
<?php endif ?>
<?php endif ?>

<?php if (!empty($reorder) && count($reorder['entries']) > 1): ?>
<details class="fold fold-small"><summary><?= $t('Change the order') ?></summary>
  <?php require __DIR__ . '/_reorder.php' ?>
</details>
<?php endif ?>

<details class="fold fold-small"><summary><?= $t('Fields of this collection') ?></summary>
  <p class="muted"><?= $t('What every entry holds. Your assistant can add or change fields; ask it, for example: “Add a field for the salary to the {name} collection.”', ['name' => $label]) ?></p>
  <ul>
    <?php foreach ($collection->fields->defs as $name => $def): ?>
      <li><strong><?= $e(Lou\Content\Fields::label($def, $name, $uiLang)) ?></strong> · <?= $e($typeNames[$def['type']] ?? $def['type']) ?><?= !empty($def['required']) ? ' · ' . $t('required') : '' ?><?= ($def['translate'] ?? true) === false ? ' · ' . $t('the same in every language') : '' ?> <small class="muted"><code><?= $e($name) ?></code></small></li>
    <?php endforeach ?>
  </ul>
  <p class="muted"><?= $t('Collection id: {!id}. Settings and fields: {!file}.', ['id' => '<code>' . $e($cid) . '</code>', 'file' => '<code>site/collections/' . $e($cid) . '.json</code>']) ?></p>
</details>
