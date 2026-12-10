<?php

declare(strict_types=1);

namespace Lou\Admin;

/**
 * Something to copy, with its Copy button right next to it. Every copy box in the admin is made here, so they all
 * look the same: the box and the button sit side by side in a .field-row (admin.css), the button as tall as a
 * one-line box, and the row no wider than a form field.
 *
 *   <?= CopyField::value('sitemap-url', $url, $t('Sitemap address'), $t('Copy')) ?>     an address, token or key
 *   <?= CopyField::text('csp-policy', $policy, $t('Copy {what}', ['what' => 'CSP']), $t('Copy')) ?>  a command, config or list
 *   <?= CopyField::prose('prompt', $prompt, $t('Copy the prompt'), $t('Copy')) ?>  a prompt or report: full width, wraps, button below
 *
 * The label is for screen readers: it names the field (value) or the button (text, e.g. "Copy the curl example").
 * Labels and button texts are HTML (what $t returns); the value is escaped here.
 * admin.js copies the field's value, or the text exactly as shown.
 */
final class CopyField
{
    /** A one-line value to paste somewhere: a read-only field that selects itself when clicked. */
    public static function value(string $id, string $value, string $label, string $button, bool $primary = false): string
    {
        $id = self::id($id);
        return '<div class="field-row">'
            . '<input class="code" id="' . $id . '" readonly value="' . self::e($value) . '" aria-label="' . $label . '" data-select>'
            . self::button($id, $button, $primary) . '</div>';
    }

    /**
     * A text that keeps its lines and spaces, such as a command, a config file or recovery codes. One-liners wrap
     * so the whole command is visible; multi-line text keeps its indentation and scrolls sideways.
     */
    public static function text(string $id, string $text, string $label, string $button): string
    {
        $id = self::id($id);
        $wrap = str_contains($text, "\n") ? '' : ' wrap';
        return '<div class="field-row field-row-top">'
            . '<pre class="code' . $wrap . '" id="' . $id . '">' . self::e($text) . '</pre>'
            . self::button($id, $button, false, $label) . '</div>';
    }

    /**
     * Longer writing meant to be pasted elsewhere, such as a prompt for an assistant or a problem report: the text
     * wraps across the full width (it never scrolls sideways) and the button sits underneath.
     */
    public static function prose(string $id, string $text, string $label, string $button): string
    {
        $id = self::id($id);
        return '<div class="copy-block">'
            . '<pre class="code wrap" id="' . $id . '">' . self::e($text) . '</pre>'
            . self::button($id, $button, false, $label) . '</div>';
    }

    private static function button(string $id, string $text, bool $primary, string $label = ''): string
    {
        return '<button class="btn' . ($primary ? ' btn-primary' : '') . '" type="button" data-copy="' . $id . '"'
            . ($label !== '' ? ' aria-label="' . $label . '"' : '') . '>' . $text . '</button>';
    }

    private static function id(string $id): string
    {
        if (!preg_match('/^[a-z][a-z0-9-]*$/', $id)) {
            throw new \InvalidArgumentException("Bad copy field id: $id");
        }
        return $id;
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
