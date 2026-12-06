<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var Lou\Content\Collection $collection */
$live = rtrim((string) ($baseUrl ?? ''), '/');
$cid = $collection->id;
$link = static fn (array $params): string => $self . '?' . http_build_query(array_filter($params + ['r' => 'entries', 'collection' => $cid], fn ($v) => $v !== '' && $v !== null), '', '&amp;', PHP_QUERY_RFC3986);
$current = ['lang' => $lang, 'term' => $term, 'q' => $q];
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
  <span class="muted"><?= $t('{n} entry|{n} entries', ['n' => $total]) ?></span>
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
  <button class="btn" type="submit"><?= $t('Filter') ?></button>
</form>

<?php if ($rows === []): ?>
  <p class="muted"><?= $total === 0 && $term === '' && $q === '' ? $t('No entries yet. Add one, or ask your assistant to add some.') : $t('No entries match.') ?></p>
<?php else: ?>
<table class="table list">
  <thead><tr><th><?= $t('Title') ?></th><?php if ($sortField): ?><th><?= $e($sortLabel) ?></th><?php endif ?><?php if ($terms): ?><th><?= $t('Terms') ?></th><?php endif ?><?php if (count($languages) > 1): ?><th><?= $t('Languages') ?></th><?php endif ?><th><?= $t('Status') ?></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): $m = $r['main']; $form = $self . '?r=entry&amp;collection=' . $e($cid) . '&amp;id=' . $e($r['id']) . '&amp;lang=' . $e($m->lang); ?>
    <tr>
      <td>
        <a class="row-title" href="<?= $form ?>"><?= $e($m->title) ?></a>
        <div class="row-actions">
          <a href="<?= $form ?>"><?= $t('Edit') ?></a>
          <?php if ($r['url'] !== null): ?>
            <a href="<?= $self ?>?r=edit&amp;page=<?= $e("$cid/{$r['id']}") ?>&amp;lang=<?= $e($m->lang) ?>"><?= $t('Edit on the page') ?></a>
            <?php if (!$r['new']): ?><a href="<?= $e($live . $r['url']) ?>" target="_blank" rel="noopener"><?= $t('View live') ?></a><?php endif ?>
          <?php endif ?>
          <form class="inline" method="post" action="<?= $self ?>?r=entry-duplicate"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="collection" value="<?= $e($cid) ?>"><input type="hidden" name="id" value="<?= $e($r['id']) ?>"><button class="link" type="submit"><?= $t('Duplicate') ?></button></form>
          <form class="inline" method="post" action="<?= $self ?>?r=entry-delete"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="collection" value="<?= $e($cid) ?>"><input type="hidden" name="id" value="<?= $e($r['id']) ?>"><button class="link link-danger" type="submit" data-confirm="<?= $t('Delete “{title}” in every language? It disappears from the site when your changes are published.', ['title' => $m->title]) ?>"><?= $t('Delete') ?></button></form>
        </div>
      </td>
      <?php if ($sortField): ?><td><?= $e(is_scalar($r['sort']) ? (string) $r['sort'] : '') ?></td><?php endif ?>
      <?php if ($terms): ?><td><?php foreach ($m->terms as $tid => $ids): foreach ($ids as $tmid): $tm = $terms[$tid]['terms'][$tmid] ?? null; if ($tm): ?><a class="badge badge-muted" href="<?= $link(['term' => "$tid:$tmid", 'lang' => $lang]) ?>"><?= $e($tm->name) ?></a> <?php endif; endforeach; endforeach ?></td><?php endif ?>
      <?php if (count($languages) > 1): ?><td><?php foreach ($languages as $l): ?><?php if (isset($r['translations'][$l])): ?><span class="badge badge-muted"><?= $e(strtoupper($l)) ?></span> <?php else: ?><a class="badge badge-warn" href="<?= $self ?>?r=entry&amp;collection=<?= $e($cid) ?>&amp;id=<?= $e($r['id']) ?>&amp;lang=<?= $e($l) ?>" title="<?= $t('Add this language') ?>"><?= $e(strtoupper($l)) ?> +</a> <?php endif ?><?php endforeach ?></td><?php endif ?>
      <td><?= match ($r['state']) {
          'draft'   => '<span class="badge badge-warn">' . $t('In your draft') . '</span>',
          'staging' => '<span class="badge badge-warn">' . $t('Waiting for review') . '</span>',
          default   => $r['new'] ? '<span class="badge badge-muted">' . $t('Not published yet') . '</span>' : '<span class="badge">' . $t('Live') . '</span>',
      } ?></td>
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
