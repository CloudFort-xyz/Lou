<?php

declare(strict_types=1);

namespace Lou\Admin;

/**
 * A file picker that looks like the Media page's upload box: a dashed box to drop the file on, with a Choose
 * button. The whole box is the input's label, so a click anywhere opens the file dialog. admin.js takes dropped
 * files and shows the chosen file's name; without JavaScript it is still a working file input.
 *
 *   <?= FileDrop::html($t('Backup file'), $t('Drop the .zip here, or choose it.'), $t('Choose file'),
 *          ['name' => 'backup', 'accept' => '.zip', 'required' => true]) ?>
 *
 * The label, hint and button are HTML (what $t returns); the input's attributes are escaped here.
 * The form around it needs enctype="multipart/form-data" as usual.
 *
 */
final class FileDrop
{
    /** @param array<string, string|bool> $attrs the input's attributes, e.g. name, accept, required, multiple */
    public static function html(string $label, string $hint, string $button, array $attrs): string
    {
        $input = '';
        foreach ($attrs as $k => $v) {
            if ($v === false) continue;
            $input .= ' ' . self::e($k) . ($v === true ? '' : '="' . self::e($v) . '"');
        }
        return '<label class="media-drop file-drop" data-file-drop>'
            . '<svg class="media-drop-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v4h16v-4"/></svg>'
            . '<span class="media-drop-text"><strong>' . $label . '</strong>'
            . '<span class="muted" data-file-name>' . $hint . '</span></span>'
            . '<span class="btn">' . $button . '</span>'
            . '<input class="visually-hidden" type="file"' . $input . '>'
            . '</label>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
