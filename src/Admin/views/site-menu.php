<?php
/**
 * Menu editor (Pages → Menu). The list is rendered here and works without JavaScript for the labels;
 * admin.js adds the move, nest and remove buttons' behaviour and writes the structure into the hidden "menu" field.
 *
 * @var callable $e
 * @var Lou\Admin\I18n $t
 * @var list<array{page: string, children: list<array>, extra: array}> $menu
 * @var array<string, array{title: string, label: string, missing: bool}> $pages
 * @var list<string> $outside
 */
$badge = static function (array $p) use ($t): string {
    return match ($p['visibility'] ?? 'live') {
        'hidden'   => '<span class="badge badge-warn">' . ($p['own'] === 'hidden' ? $t('Hidden') : $t('Hidden with its parent')) . '</span> ',
        'unlisted' => '<span class="badge badge-muted">' . $t('Only with the link') . '</span> ',
        default    => '',
    };
};
$item = function (string $id, array $children = [], array $extra = []) use (&$item, $e, $t, $pages, $lang, $badge): string {
    $p = $pages[$id] ?? ['title' => $id, 'label' => '', 'missing' => true];
    $out = '<li class="menu-item" data-page="' . $e($id) . '" data-extra="' . $e(json_encode((object) $extra, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '">'
        . '<div class="menu-row"><span class="menu-grip" draggable="true" title="' . $t('Drag to move') . '" aria-hidden="true">⠿</span>'
        . '<span class="menu-name"><strong>' . $e($p['title']) . '</strong> ' . $badge($p) . '<small class="muted"><code>' . $e($id) . '</code></small></span>';
    if ($p['missing']) {
        $out .= '<span class="muted">' . $t('No {lang} translation, so it is left out of this language\'s menu.', ['lang' => strtoupper($lang)]) . '</span>';
    } else {
        $out .= '<label class="menu-label"><span class="sr">' . $t('Menu label') . '</span>'
            . '<input name="labels[' . $e($id) . ']" maxlength="80" value="' . $e($p['label']) . '" placeholder="' . $e($p['title']) . '" aria-label="' . $t('Menu label: {page}', ['page' => $p['title']]) . '"></label>';
    }
    $out .= '<span class="menu-acts">'
        . '<button class="btn" type="button" data-act="up" title="' . $t('Move up') . '" aria-label="' . $t('Move up') . '">↑</button>'
        . '<button class="btn" type="button" data-act="down" title="' . $t('Move down') . '" aria-label="' . $t('Move down') . '">↓</button>'
        . '<button class="btn" type="button" data-act="out" title="' . $t('Move out of the submenu') . '" aria-label="' . $t('Move out of the submenu') . '">←</button>'
        . '<button class="btn" type="button" data-act="in" title="' . $t('Put under the item above (submenu)') . '" aria-label="' . $t('Put under the item above (submenu)') . '">→</button>'
        . '<button class="btn btn-small btn-danger" type="button" data-act="remove">' . $t('Remove') . '</button>'
        . '</span><button class="btn btn-small menu-add" type="button" data-act="add">' . $t('Add to menu') . '</button></div>';
    if ($children) {
        $out .= '<ol>';
        foreach ($children as $c) {
            $out .= $item($c['page'], $c['children'], $c['extra']);
        }
        $out .= '</ol>';
    }
    return $out . '</li>';
};
$json = static function (array $items) use (&$json): array {
    return array_map(fn ($i) => ['page' => $i['page'], 'extra' => (object) $i['extra'], 'children' => $json($i['children'])], $items);
};
?>
<div class="page-head"><h1><?= $t('Menu') ?></h1></div>

<div class="alert"><strong><?= $t('The menu appears on every page.') ?></strong> <?= $t('The order and the submenus are the same in every language. The labels are set per language: an empty label uses the page title.') ?></div>

<?php if (count($languages) > 1): ?>
<nav class="lang-switch" aria-label="<?= $t('Language') ?>">
  <?php foreach ($languages as $l): ?>
    <a href="<?= $self ?>?r=site-menu&amp;lang=<?= $e($l) ?>"<?= $l === $lang ? ' aria-current="page"' : '' ?>><?= $e(strtoupper($l)) ?></a>
  <?php endforeach ?>
</nav>
<?php endif ?>

<form method="post" action="<?= $self ?>?r=site-menu" class="widget settings-section stack" id="menu-form">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="lang" value="<?= $e($lang) ?>">
  <input type="hidden" name="menu" value="<?= $e(json_encode($json($menu), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>">
  <h2><?= $t('In the menu') ?></h2>
  <ol class="menu-tree" data-max-depth="<?= (int) $maxDepth ?>">
    <?php foreach ($menu as $i): ?><?= $item($i['page'], $i['children'], $i['extra']) ?><?php endforeach ?>
  </ol>
  <p class="muted menu-empty"<?= $menu ? ' hidden' : '' ?>><?= $t('The menu is empty.') ?></p>
  <h2><?= $t('Not in the menu') ?></h2>
  <ul class="menu-outside">
    <?php foreach ($outside as $id): ?><?= $item($id) ?><?php endforeach ?>
  </ul>
  <p class="muted"><?= $t('Removing a page from the menu doesn\'t delete it: it stays on the site at its address.') ?>
  <?= $t('Drag items by their handle, or use the arrow buttons. Hidden and “Only with the link” pages keep their place but don’t show in the menu until they are live.') ?></p>
  <p class="muted"><?= $t('Saving puts the changes in your draft. Nothing changes on the live site until they are published on the Review page.') ?></p>
  <p><button class="btn btn-primary" type="submit"><?= $t('Save menu') ?></button><span class="sr" role="status" aria-live="polite" id="menu-status"></span></p>
</form>
