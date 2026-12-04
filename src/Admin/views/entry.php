<?php
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
/** @var Lou\Content\Collection $collection */
use Lou\Content\Fields;

$cid = $collection->id;
$live = rtrim((string) ($baseUrl ?? ''), '/');
$thumb = static fn (string $src): string => (str_starts_with($src, '/') ? $assets : '') . $src;
$langName = static fn (string $l): string => strtoupper($l);

/**
 * One field's input(s). $name is the input name (f[lead], f[facts][0][label]); $path the field path (lead, facts.0.label),
 * which names uploads as file__facts__0__photo.
 */
$render = static function (array $def, string $field, mixed $value, string $name, string $path) use (&$render, $e, $t, $thumb, $pages, $linked, $uiLang): string {
    $label = $e(Fields::label($def, $field, $uiLang)) . (!empty($def['required']) ? ' <span class="req" title="' . $t('required') . '">*</span>' : '');
    $help = $def['help'] ?? null;
    $help = is_array($help) ? (string) ($help[$uiLang] ?? $help['en'] ?? reset($help)) : (string) ($help ?? '');
    $helpHtml = $help !== '' ? '<small class="muted">' . $e($help) . '</small>' : '';
    $shared = ($def['translate'] ?? true) === false ? ' <small class="muted shared-note">' . $t('the same in every language') . '</small>' : '';
    $file = 'file__' . str_replace('.', '__', $path);
    $req = !empty($def['required']) ? ' required' : '';
    $str = is_scalar($value) ? (string) $value : '';
    switch ($def['type']) {
        case 'text':
            return '<label>' . $label . $shared . $helpHtml . '<input name="' . $e($name) . '" value="' . $e($str) . '"' . (isset($def['max']) ? ' maxlength="' . (int) $def['max'] . '"' : '') . $req . '></label>';
        case 'url':
            return '<label>' . $label . $shared . $helpHtml . '<input name="' . $e($name) . '" value="' . $e($str) . '" inputmode="url" placeholder="https://"' . $req . '></label>';
        case 'email':
            return '<label>' . $label . $shared . $helpHtml . '<input type="email" name="' . $e($name) . '" value="' . $e($str) . '"' . $req . '></label>';
        case 'textarea':
            return '<label>' . $label . $shared . $helpHtml . '<textarea name="' . $e($name) . '" rows="4"' . (isset($def['max']) ? ' maxlength="' . (int) $def['max'] . '"' : '') . $req . '>' . $e($str) . '</textarea></label>';
        case 'rich':
            return '<label>' . $label . $shared . $helpHtml . '<textarea name="' . $e($name) . '" rows="10" class="rich-source" data-rich="1"' . $req . '>' . $e($str) . '</textarea></label>';
        case 'number':
            $attrs = '';
            foreach (['min', 'max', 'step'] as $k) {
                $attrs .= isset($def[$k]) ? ' ' . $k . '="' . $e((string) $def[$k]) . '"' : '';
            }
            return '<label>' . $label . $shared . $helpHtml . '<input type="number" name="' . $e($name) . '" value="' . $e($str) . '"' . ($attrs ?: ' step="any"') . $req . '></label>';
        case 'date':
            return '<label>' . $label . $shared . $helpHtml . '<input type="date" name="' . $e($name) . '" value="' . $e($str) . '"' . $req . '></label>';
        case 'datetime':
            return '<label>' . $label . $shared . $helpHtml . '<input type="datetime-local" name="' . $e($name) . '" value="' . $e(substr($str, 0, 16)) . '"' . $req . '></label>';
        case 'boolean':
            return '<label class="check"><input type="hidden" name="' . $e($name) . '" value="0"><input type="checkbox" name="' . $e($name) . '" value="1"' . ($value === true ? ' checked' : '') . '> ' . $label . $shared . $helpHtml . '</label>';
        case 'select':
        case 'entry':
            $options = $def['type'] === 'select' ? Fields::options($def, $uiLang) : ($linked[$def['collection']] ?? []);
            if (!empty($def['multiple'])) {
                $picked = array_map('strval', is_array($value) ? $value : []);
                $out = '<fieldset class="choices"><legend>' . $label . $shared . '</legend>' . $helpHtml . '<input type="hidden" name="' . $e($name) . '[]" value="">';
                foreach ($options as $k => $l) {
                    $out .= '<label class="check"><input type="checkbox" name="' . $e($name) . '[]" value="' . $e((string) $k) . '"' . (in_array((string) $k, $picked, true) ? ' checked' : '') . '> ' . $e($l) . '</label>';
                }
                return $out . ($options === [] ? '<p class="muted">' . $t('Nothing to choose from yet.') . '</p>' : '') . '</fieldset>';
            }
            $out = '<label>' . $label . $shared . $helpHtml . '<select name="' . $e($name) . '"' . $req . '><option value="">—</option>';
            foreach ($options as $k => $l) {
                $out .= '<option value="' . $e((string) $k) . '"' . ((string) $k === $str ? ' selected' : '') . '>' . $e($l) . '</option>';
            }
            return $out . '</select></label>';
        case 'link':
            $v = is_array($value) ? $value : [];
            $out = '<fieldset class="link-field"><legend>' . $label . $shared . '</legend>' . $helpHtml
                . '<label>' . $t('Page') . '<select name="' . $e($name) . '[page]"><option value="">' . $t('— a web address instead —') . '</option>';
            foreach ($pages as $id => $title) {
                $out .= '<option value="' . $e($id) . '"' . ((string) ($v['page'] ?? '') === $id ? ' selected' : '') . '>' . $e($title) . '</option>';
            }
            return $out . '</select></label>'
                . '<label>' . $t('Web address') . '<input name="' . $e($name) . '[href]" value="' . $e((string) ($v['href'] ?? '')) . '" inputmode="url" placeholder="https://"></label>'
                . '<label>' . $t('Link text') . '<input name="' . $e($name) . '[label]" value="' . $e((string) ($v['label'] ?? '')) . '"></label></fieldset>';
        case 'image':
            $v = is_array($value) ? $value : [];
            $src = (string) ($v['src'] ?? '');
            $out = '<fieldset class="image-field"><legend>' . $label . $shared . '</legend>' . $helpHtml;
            if ($src !== '') {
                $out .= '<img class="thumb" src="' . $e($thumb($src)) . '" alt="">'
                    . '<input type="hidden" name="' . $e($name) . '[src]" value="' . $e($src) . '">';
                foreach (['width', 'height'] as $k) {
                    $out .= isset($v[$k]) ? '<input type="hidden" name="' . $e($name) . '[' . $k . ']" value="' . (int) $v[$k] . '">' : '';
                }
            }
            $out .= '<label>' . ($src !== '' ? $t('Replace with') : $t('Upload an image')) . ' <input type="file" name="' . $e($file) . '" accept="image/jpeg,image/png,image/webp,image/gif"></label>'
                . '<label>' . $t('Description (alt text)') . ' <input name="' . $e($name) . '[alt]" maxlength="300" value="' . $e((string) ($v['alt'] ?? '')) . '"></label>';
            if ($src !== '') {
                $out .= '<label class="check"><input type="checkbox" name="' . $e($name) . '[remove]" value="1"> ' . $t('Remove the image') . '</label>';
            }
            return $out . '</fieldset>';
        case 'gallery':
            $out = '<fieldset class="gallery-field"><legend>' . $label . $shared . '</legend>' . $helpHtml . '<div class="gallery">';
            foreach (is_array($value) ? array_values($value) : [] as $i => $img) {
                if (!is_array($img) || empty($img['src'])) {
                    continue;
                }
                $n = $e($name) . '[' . $i . ']';
                $out .= '<div class="gallery-item"><img class="thumb" src="' . $e($thumb((string) $img['src'])) . '" alt="">'
                    . '<input type="hidden" name="' . $n . '[src]" value="' . $e((string) $img['src']) . '">'
                    . (isset($img['width']) ? '<input type="hidden" name="' . $n . '[width]" value="' . (int) $img['width'] . '">' : '')
                    . (isset($img['height']) ? '<input type="hidden" name="' . $n . '[height]" value="' . (int) $img['height'] . '">' : '')
                    . '<label>' . $t('Description (alt text)') . '<input name="' . $n . '[alt]" value="' . $e((string) ($img['alt'] ?? '')) . '"></label>'
                    . '<label class="check"><input type="checkbox" name="' . $n . '[remove]" value="1"> ' . $t('Remove') . '</label></div>';
            }
            return $out . '</div><label>' . $t('Add images') . ' <input type="file" name="' . $e($file) . '[]" multiple accept="image/jpeg,image/png,image/webp,image/gif"></label></fieldset>';
        case 'list':
            $rows = is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
            $next = count($rows);
            $row = static function (array $data, int $i, bool $spare) use ($render, $def, $name, $path, $t, $e): string {
                $out = '<fieldset class="list-row"' . ($spare ? ' data-spare="1"' : '') . ' data-index="' . $i . '"><legend>' . ($spare ? $t('New row') : $t('Row {n}', ['n' => $i + 1])) . '</legend>';
                foreach ($def['fields'] as $sub => $subDef) {
                    $out .= $render($subDef, (string) $sub, $data[$sub] ?? null, $name . '[' . $i . '][' . $sub . ']', "$path.$i.$sub");
                }
                if (!$spare) {
                    $out .= '<label class="check row-remove"><input type="checkbox" name="' . $e($name) . '[' . $i . '][_remove]" value="1"> ' . $t('Remove this row') . '</label>';
                }
                // the spare row may stay empty: its inputs are never required (the server checks the rows that are filled in)
                return ($spare ? str_replace(' required', '', $out) : $out) . '</fieldset>';
            };
            $out = '<fieldset class="list-field" data-list="' . $e($name) . '" data-files="' . $e('file__' . str_replace('.', '__', $path) . '__') . '" data-next="' . ($next + 1) . '"><legend>' . $label . $shared . '</legend>' . $helpHtml;
            foreach ($rows as $i => $data) {
                $out .= $row($data, $i, false);
            }
            return $out . $row([], $next, true) . '</fieldset>';
    }
    return '';
};
$merged = array_replace($fields, $shared['fields'] ?? []);
$title = (string) ($data['title'] ?? '');
?>
<div class="page-head">
  <h1><?= $id === '' ? $t('New: {type}', ['type' => $singular]) : $e($title !== '' ? $title : $id) ?></h1>
  <a href="<?= $self ?>?r=entries&amp;collection=<?= $e($cid) ?>&amp;lang=<?= $e($lang) ?>">← <?= $e($collectionLabel) ?></a>
  <?php if ($url !== null): ?>
    <a href="<?= $self ?>?r=edit&amp;page=<?= $e("$cid/$id") ?>&amp;lang=<?= $e($lang) ?>"><?= $t('Edit on the page') ?></a>
  <?php endif ?>
</div>

<?php if (count($languages) > 1 && $id !== ''): ?>
<nav class="lang-switch" aria-label="<?= $t('Language') ?>">
  <?php foreach ($languages as $l): ?>
    <a href="<?= $self ?>?r=entry&amp;collection=<?= $e($cid) ?>&amp;id=<?= $e($id) ?>&amp;lang=<?= $e($l) ?>"<?= $l === $lang ? ' aria-current="page"' : '' ?>><?= $e($langName($l)) ?><?= in_array($l, $existing, true) ? '' : ' +' ?></a>
  <?php endforeach ?>
</nav>
<?php endif ?>

<?php if ($copiedFrom !== null): ?>
  <div class="alert"><strong><?= $t('This entry has no {lang} version yet.', ['lang' => $langName($lang)]) ?></strong> <?= $t('The form starts with the {from} text: translate it and save to add this language.', ['from' => $langName($copiedFrom)]) ?></div>
<?php endif ?>

<form method="post" action="<?= $self ?>?r=entry" enctype="multipart/form-data" class="widget settings-section stack entry-form">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="collection" value="<?= $e($cid) ?>">
  <input type="hidden" name="id" value="<?= $e($id) ?>">
  <input type="hidden" name="lang" value="<?= $e($lang) ?>">
  <?php if (count($languages) > 1 && $id === ''): ?>
    <p class="muted"><?= $t('You are writing the {lang} version. Other languages can be added after saving.', ['lang' => $langName($lang)]) ?></p>
  <?php endif ?>
  <label><?= $t('Title') ?> <span class="req" title="<?= $t('required') ?>">*</span><input name="title" value="<?= $e($title) ?>" required maxlength="200"></label>

  <?php foreach ($collection->fields->defs as $name => $def): ?>
    <?= $render($def, $name, $merged[$name] ?? null, "f[$name]", $name) ?>
  <?php endforeach ?>

  <?php foreach ($terms as $tid => $tx): $picked = $shared['terms'][$tid] ?? $data['terms'][$tid] ?? []; ?>
    <fieldset class="choices"><legend><?= $e($tx['label']) ?> <small class="muted shared-note"><?= $t('the same in every language') ?></small></legend>
      <?php foreach ($tx['terms'] as $tm): ?>
        <label class="check"><input type="checkbox" name="terms[<?= $e($tid) ?>][]" value="<?= $e($tm->id) ?>"<?= in_array($tm->id, (array) $picked, true) ? ' checked' : '' ?>> <?= $e($tm->name) ?></label>
      <?php endforeach ?>
      <?php if ($tx['terms'] === []): ?><p class="muted"><?= $t('No terms yet.') ?></p><?php endif ?>
      <a class="small" href="<?= $self ?>?r=terms&amp;taxonomy=<?= $e($tid) ?>&amp;collection=<?= $e($cid) ?>"><?= $t('Manage {name}', ['name' => $tx['label']]) ?></a>
    </fieldset>
  <?php endforeach ?>

  <details class="fold fold-small"><summary><?= $t('Web address and search engines') ?></summary>
    <div class="stack">
      <?php if ($canSlug): ?>
        <label><?= $t('Web address (slug)') ?> <input name="slug" value="<?= $e((string) ($data['slug'] ?? '')) ?>" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="<?= $t('made from the title') ?>"><?php if ($url !== null): ?><small class="muted"><?= $e($url) ?></small><?php endif ?></label>
      <?php elseif ($url !== null): ?>
        <p class="muted"><?= $t('Web address') ?>: <code><?= $e($url) ?></code></p>
      <?php endif ?>
      <label><?= $t('Search engine description') ?> <textarea name="description" rows="2" maxlength="500"><?= $e((string) ($data['description'] ?? '')) ?></textarea></label>
      <label><?= $t('Search engine title') ?> <input name="seo_title" value="<?= $e((string) ($data['seo_title'] ?? '')) ?>" maxlength="200"></label>
      <label class="check"><input type="checkbox" name="noindex" value="1"<?= !empty($data['noindex']) ? ' checked' : '' ?>> <?= $t('Hide from search engines') ?></label>
    </div>
  </details>
  <?php if (ltrim($collection->sort, '-') === 'order'): ?>
  <details class="fold fold-small"><summary><?= $t('Position in the list') ?></summary>
    <label><?= $t('Order (lower numbers come first)') ?> <input type="number" name="order" value="<?= $e((string) ($shared['order'] ?? $data['order'] ?? '')) ?>"></label>
  </details>
  <?php endif ?>

  <p class="muted"><?= $t('Saving puts the changes in your draft. Nothing changes on the live site until they are published on the Review page.') ?></p>
  <p><button class="btn btn-primary" type="submit"><?= $id === '' ? $t('Create') : $t('Save') ?></button></p>
</form>

<?php if ($id !== ''): ?>
<form method="post" action="<?= $self ?>?r=entry-delete" class="danger-zone">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="collection" value="<?= $e($cid) ?>">
  <input type="hidden" name="id" value="<?= $e($id) ?>">
  <button class="btn btn-danger" type="submit" data-confirm="<?= $t('Delete “{title}” in every language? It disappears from the site when your changes are published.', ['title' => $title]) ?>"><?= $t('Delete this entry') ?></button>
  <small class="muted">id: <code><?= $e($id) ?></code></small>
</form>
<?php endif ?>
