<?php
/**
 * The input(s) of one schema field, shared by the entry form (entry.php) and the page fields form (page-fields.php).
 * Include it as: $render = require __DIR__ . '/_field.php'; with $e, $t, $thumb, $pages, $linked and $uiLang set.
 * Returns a closure: $render($def, $field, $value, $name, $path).
 */
/** @var callable $e */
/** @var Lou\Admin\I18n $t */
use Lou\Content\Fields;

/**
 * One field's input(s). $name is the input name (f[lead], f[facts][0][label]); $path the field path (lead, facts.0.label),
 * which names uploads as file__facts__0__photo.
 */
return static function (array $def, string $field, mixed $value, string $name, string $path) use (&$render, $e, $t, $thumb, $pages, $linked, $uiLang): string {
    $label = $e(Fields::label($def, $field, $uiLang)) . (!empty($def['required']) ? ' <span class="req" title="' . $t('required') . '">*</span>' : '');
    $shared = ($def['translate'] ?? true) === false ? ' <small class="muted shared-note">' . $t('the same in every language') . '</small>' : '';
    // one grid item for the name, the * and the note: in a grid label (.stack label) each would get its own row
    $head = '<span class="field-label">' . $label . $shared . '</span>';
    $help = $def['help'] ?? null;
    $help = is_array($help) ? (string) ($help[$uiLang] ?? $help['en'] ?? reset($help)) : (string) ($help ?? '');
    $helpHtml = $help !== '' ? '<small class="muted">' . $e($help) . '</small>' : '';
    $file = 'file__' . str_replace('.', '__', $path);
    $req = !empty($def['required']) ? ' required' : '';
    $str = is_scalar($value) ? (string) $value : '';
    // "Choose from Media" (admin.js): fills a hidden input with the picked file's address; hidden without JavaScript
    $mediaPick = static fn (string $kind, string $input, string $id, bool $slot = false): string => '<input type="hidden" name="' . $e($input) . '" id="' . $id . '"' . ($slot ? ' data-slot-media' : '') . '>'
        . '<p class="row"><button class="btn" type="button" data-media-pick="' . $kind . '" data-media-target="' . $id . '" data-media-label="' . $id . '-name" hidden>'
        . $t('Choose from Media') . '</button> <span class="muted" id="' . $id . '-name"></span></p>';
    switch ($def['type']) {
        case 'text':
            return '<label>' . $head . $helpHtml . '<input name="' . $e($name) . '" value="' . $e($str) . '"' . (isset($def['max']) ? ' maxlength="' . (int) $def['max'] . '"' : '') . $req . '></label>';
        case 'url':
            return '<label>' . $head . $helpHtml . '<input name="' . $e($name) . '" value="' . $e($str) . '" inputmode="url" placeholder="https://"' . $req . '></label>';
        case 'email':
            return '<label>' . $head . $helpHtml . '<input type="email" name="' . $e($name) . '" value="' . $e($str) . '"' . $req . '></label>';
        case 'textarea':
            return '<label>' . $head . $helpHtml . '<textarea name="' . $e($name) . '" rows="4"' . (isset($def['max']) ? ' maxlength="' . (int) $def['max'] . '"' : '') . $req . '>' . $e($str) . '</textarea></label>';
        case 'rich':
            return '<label>' . $head . $helpHtml . '<textarea name="' . $e($name) . '" rows="10" class="rich-source" data-rich="1"' . $req . '>' . $e($str) . '</textarea></label>';
        case 'number':
            $attrs = '';
            foreach (['min', 'max', 'step'] as $k) {
                $attrs .= isset($def[$k]) ? ' ' . $k . '="' . $e((string) $def[$k]) . '"' : '';
            }
            return '<label>' . $head . $helpHtml . '<input type="number" name="' . $e($name) . '" value="' . $e($str) . '"' . ($attrs ?: ' step="any"') . $req . '></label>';
        case 'date':
            return '<label>' . $head . $helpHtml . '<input type="date" name="' . $e($name) . '" value="' . $e($str) . '"' . $req . '></label>';
        case 'datetime':
            return '<label>' . $head . $helpHtml . '<input type="datetime-local" name="' . $e($name) . '" value="' . $e(substr($str, 0, 16)) . '"' . $req . '></label>';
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
            $out = '<label>' . $head . $helpHtml . '<select name="' . $e($name) . '"' . $req . '><option value="">—</option>';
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
            $pickId = 'pick-' . substr(md5($name), 0, 10);
            $src = (string) ($v['src'] ?? '');
            // data-image-slot (admin.js): the shape hints and the crop box; "ratio" is the shape the design shows the image at
            $slot = ' data-image-slot' . (isset($def['ratio']) ? ' data-ratio="' . $e($def['ratio']) . '"' : '')
                . ($src !== '' ? ' data-current-src="' . $e($src) . '" data-current-url="' . $e($thumb($src)) . '"' : '')
                . (isset($v['width'], $v['height']) ? ' data-current-w="' . (int) $v['width'] . '" data-current-h="' . (int) $v['height'] . '"' : '');
            $out = '<fieldset class="image-field"' . $slot . '><legend>' . $label . $shared . '</legend>' . $helpHtml;
            if ($src !== '') {
                $out .= '<img class="thumb" src="' . $e($thumb($src)) . '" alt="" data-slot-preview>'
                    . '<input type="hidden" name="' . $e($name) . '[src]" value="' . $e($src) . '">';
                foreach (['width', 'height'] as $k) {
                    $out .= isset($v[$k]) ? '<input type="hidden" name="' . $e($name) . '[' . $k . ']" value="' . (int) $v[$k] . '">' : '';
                }
            }
            $out .= '<label>' . ($src !== '' ? $t('Replace with') : $t('Upload an image')) . ' <input type="file" name="' . $e($file) . '" accept="image/jpeg,image/png,image/webp,image/gif"></label>'
                . $mediaPick('image', $name . '[media]', $pickId, true)
                . '<input type="hidden" name="' . $e($name) . '[crop]" data-slot-crop>'
                . '<label>' . $t('Description (alt text)') . ' <input name="' . $e($name) . '[alt]" maxlength="300" value="' . $e((string) ($v['alt'] ?? '')) . '"></label>';
            if ($src !== '') {
                $out .= '<label class="check"><input type="checkbox" name="' . $e($name) . '[remove]" value="1"> ' . $t('Remove the image') . '</label>';
            }
            return $out . '</fieldset>';
        case 'html':
            return '<label>' . $head . $helpHtml . '<textarea name="' . $e($name) . '" rows="12" class="snippet-input" spellcheck="false" autocapitalize="off"' . $req . '>' . $e($str) . '</textarea>'
                . '<small class="muted">' . $t('HTML. Scripts, styles, frames and forms are removed when saved.') . '</small></label>';
        case 'oembed':
            $v = is_array($value) ? $value : ['url' => $str];
            return '<fieldset class="embed-field"><legend>' . $label . $shared . '</legend>' . $helpHtml
                . '<label>' . $t('Address of the video or track') . '<input name="' . $e($name) . '[url]" value="' . $e((string) ($v['url'] ?? '')) . '" inputmode="url" placeholder="https://www.youtube.com/watch?v=…"' . $req . '></label>'
                . '<small class="muted">' . $t('YouTube, Vimeo, Spotify or SoundCloud. The player loads only when a visitor clicks it.') . '</small>'
                . '<label>' . $t('Title (optional, the provider\'s title otherwise)') . '<input name="' . $e($name) . '[title]" value="' . $e((string) ($v['title'] ?? '')) . '" maxlength="300"></label></fieldset>';
        case 'video':
            $v = is_array($value) ? $value : [];
            $src = (string) ($v['src'] ?? '');
            $poster = is_array($v['poster'] ?? null) ? $v['poster'] : [];
            $out = '<fieldset class="video-field"><legend>' . $label . $shared . '</legend>' . $helpHtml;
            if ($src !== '') {
                $out .= '<p><a href="' . $e($thumb($src)) . '" target="_blank" rel="noopener">' . $e(basename($src)) . '</a></p>'
                    . '<input type="hidden" name="' . $e($name) . '[src]" value="' . $e($src) . '">';
            }
            $out .= '<label>' . ($src !== '' ? $t('Replace with') : $t('Upload a video')) . ' <input type="file" name="' . $e($file) . '" accept="video/mp4,video/webm,video/ogg,video/quicktime"></label>'
                . $mediaPick('video', $name . '[media]', 'pick-' . substr(md5($name), 0, 10))
                . '<small class="muted">' . $t('MP4 plays everywhere. The file is used as it is, so keep it small.') . '</small>';
            if (!empty($poster['src'])) {
                $out .= '<img class="thumb" src="' . $e($thumb((string) $poster['src'])) . '" alt="">'
                    . '<input type="hidden" name="' . $e($name) . '[poster][src]" value="' . $e((string) $poster['src']) . '">';
                foreach (['width', 'height'] as $k) {
                    $out .= isset($poster[$k]) ? '<input type="hidden" name="' . $e($name) . '[poster][' . $k . ']" value="' . (int) $poster[$k] . '">' : '';
                }
            }
            $out .= '<label>' . $t('Cover image (shown before it plays)') . ' <input type="file" name="' . $e($file . '__poster') . '" accept="image/jpeg,image/png,image/webp,image/gif"></label>';
            if ($src !== '') {
                $out .= '<label class="check"><input type="checkbox" name="' . $e($name) . '[remove]" value="1"> ' . $t('Remove the video') . '</label>';
            }
            return $out . '</fieldset>';
        case 'file':
            $v = is_array($value) ? $value : [];
            $src = (string) ($v['src'] ?? '');
            $types = isset($def['accept']) ? array_map('strval', $def['accept']) : Fields::FILE_TYPES;
            $out = '<fieldset class="file-field"><legend>' . $label . $shared . '</legend>' . $helpHtml;
            if ($src !== '') {
                $out .= '<p><a href="' . $e($thumb($src)) . '" target="_blank" rel="noopener">' . $e(basename($src)) . '</a>'
                    . (isset($v['size']) ? ' <small class="muted">' . $e(number_format((int) $v['size'] / 1048576, 1)) . ' MB</small>' : '') . '</p>'
                    . '<input type="hidden" name="' . $e($name) . '[src]" value="' . $e($src) . '">'
                    . (isset($v['size']) ? '<input type="hidden" name="' . $e($name) . '[size]" value="' . (int) $v['size'] . '">' : '');
            }
            $out .= '<label>' . ($src !== '' ? $t('Replace with') : $t('Upload a file')) . ' <input type="file" name="' . $e($file) . '" accept="' . $e(implode(',', array_map(fn ($x) => ".$x", $types))) . '"></label>'
                . $mediaPick('file', $name . '[media]', 'pick-' . substr(md5($name), 0, 10))
                . '<small class="muted">' . $t('Allowed: {types}', ['types' => implode(', ', $types)]) . '</small>'
                . '<label>' . $t('Link text (the file name otherwise)') . ' <input name="' . $e($name) . '[label]" maxlength="200" value="' . $e((string) ($v['label'] ?? '')) . '"></label>';
            if ($src !== '') {
                $out .= '<label class="check"><input type="checkbox" name="' . $e($name) . '[remove]" value="1"> ' . $t('Remove the file') . '</label>';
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
            return $out . '</div><label>' . $t('Add images') . ' <input type="file" name="' . $e($file) . '[]" multiple accept="image/jpeg,image/png,image/webp,image/gif"></label>'
                . $mediaPick('image', $name . '[_media]', 'pick-' . substr(md5($name), 0, 10)) . '</fieldset>';
        case 'group':
            $out = '<fieldset class="group-field"><legend>' . $label . $shared . '</legend>' . $helpHtml;
            foreach ($def['fields'] as $sub => $subDef) {
                $out .= $render($subDef, (string) $sub, is_array($value) ? $value[$sub] ?? null : null, $name . '[' . $sub . ']', "$path.$sub");
            }
            return $out . '</fieldset>';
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
