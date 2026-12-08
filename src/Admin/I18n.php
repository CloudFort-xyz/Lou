<?php

declare(strict_types=1);

namespace Lou\Admin;

use Lou\Support\Html;

/**
 * Admin UI translations, gettext style: the English text is the key, so English needs no file
 * and a missing translation shows the English text instead of breaking.
 *
 * Translations live in src/Admin/lang/<code>.php and return ['English text' => 'translation'].
 * Placeholders: {name} is replaced with an escaped value, {!name} with a value that is already
 * HTML (such as a <time> element). "One|Many" picks a form by {n} (n === 1 → first form);
 * a translation without "|" (Hungarian nouns don't take a plural after a number) is used as is.
 * The message text itself comes from Lou's own files and may contain simple markup (<code>, <strong>).
 */
final class I18n
{
    /** Admin UI languages, by code, in their own language. */
    public const LANGUAGES = ['en' => 'English', 'hu' => 'Magyar'];

    /**
     * Strings the admin's scripts need (admin.js, Scripts::OPTIONAL, editor.js); they are handed to them in <body data-i18n> (editor.js, inside the
     * same-origin preview, reads them from the admin page around it).
     */
    public const JS = [
        // rich.js: the text editor of the page editor's sidebar and the entry forms, and its link dialog
        'Text formatting', 'Bold', 'Italic', 'Link', 'Heading', 'Subheading', 'click again for a paragraph', 'Bulleted list',
        'Numbered list', 'Clear formatting', 'Add a link', 'Change the link', 'Page on this site', '— a web address instead —',
        'Web address', 'An address starts with https://, / or mailto:. A page link follows the page if its address changes.',
        'Add the link', 'Save the link', 'Remove the link', 'Choose a page or type an address.',
        'This address would not work as a link. Start it with https://, / or mailto:.', 'Fill in this field.',
        'Move up', 'Move down', 'Add row',
        'Working…', 'The connection was lost. Trying again…', 'Copied', 'Press Ctrl+C', 'Saved to your draft.', 'Saved.', 'Saving failed', 'Saving…',
        'Server error ({status})', 'Uploading…', 'Edit: {title}', 'Creating the link…',
        'Live viewer link, valid for a day', 'Preview link, valid for {days} days', '{text}, copied to the clipboard.', 'Failed',
        'Expand all', 'Collapse all', 'Undo: {label}', 'Redo: {label}', 'Nothing to undo', 'Nothing to redo',
        'Undoing…', 'Redoing…', 'Undone: {label}.', 'Redone: {label}.', 'Deleting…', 'Duplicating…', 'Moving…',
        'Duplicated.', 'Deleted.', 'Moved.', 'Not changed in {langs}, because that list is different there.',
        'This page is hidden from search engines.', 'Title: {t}/60 characters. Description: {d}/160 characters.',
        'set on this page', 'first image of the page', 'site default', 'none', 'Removed from the menu.', 'Added to the menu.',
        // the image hints and the crop box (data-image-slot)
        'Crop', '{w} × {h} pixels', 'Crop the picture', 'Drag the frame to move it, or a corner to resize it. The arrow keys move it too, and + and − change its size.', 'Part of the picture to keep', 'Shape', 'Use this crop', 'Free', 'The current picture is wide ({ratio}). A new one in the same shape keeps the layout as it is.', 'The current picture is tall ({ratio}). A new one in the same shape keeps the layout as it is.', 'The current picture is square ({ratio}). A new one in the same shape keeps the layout as it is.', 'This spot shows pictures in a wide shape ({ratio}).', 'This spot shows pictures in a tall shape ({ratio}).', 'This spot shows pictures in a square shape ({ratio}).', 'Cropped to {size}.', 'For a sharp result, use at least {size}.', 'This picture is a different shape ({ratio}) from the spot ({target}), so part of it will be cut off on the page. Crop it to choose which part shows.', 'This picture is a different shape ({ratio}) from the spot ({target}), so the page may not look as designed. Crop it to fit.', 'This picture is quite small ({size}) and may look blurry here.', 'It fits the spot.', 'Good fit: the right shape, {size}.', 'Change the crop', 'Crop to fit', 'Choose the part to keep', 'Crop the current picture', 'Same as now ({ratio})', 'Fit the spot ({ratio})', 'Don\'t crop', 'The cropped part',
        'Choose from Media', 'Search', 'Cancel', 'Loading…', 'No files of this kind yet. Upload them on the Media page.',
        'Search by name', 'Chosen: {name}', '{n} selected',
        // editor.js: the text editing hints, the item toolbar and the "restore unsaved text" box
        'This text is on every page.', 'Editing text. Enter or click outside to save, Esc to cancel.',
        'Editing in the sidebar. Click outside or Done to save, Esc to cancel.',
        'Duplicate', 'Delete', 'Keep', 'Move left', 'Move right',
        'Delete this item?', 'Delete this item', 'Keep this item', 'Duplicate this item', 'The last item can\'t be deleted',
        'Delete this paragraph?', 'Delete this paragraph', 'Keep this paragraph', 'Duplicate this paragraph', 'The last paragraph can\'t be deleted',
        'You have unsaved text from {time}.', 'The saved version of this text has changed since you started typing.',
        'Restore my text', 'Keep the saved version',
    ];

    /** @param array<string, string> $messages */
    private function __construct(public readonly string $lang, private readonly array $messages)
    {
    }

    public static function load(string $lang): self
    {
        if (!isset(self::LANGUAGES[$lang])) {
            $lang = 'en';
        }
        $file = __DIR__ . "/lang/$lang.php";
        return new self($lang, $lang !== 'en' && is_file($file) ? (array) require $file : []);
    }

    /** The best admin language for an Accept-Language header, or null if none fits. */
    public static function negotiate(string $header): ?string
    {
        $best = null;
        $bestQ = 0.0;
        foreach (explode(',', $header) as $part) {
            $bits = explode(';', trim($part));
            $code = strtolower(substr(trim($bits[0]), 0, 2));
            $q = 1.0;
            foreach (array_slice($bits, 1) as $b) {
                if (preg_match('/^\s*q=([0-9.]+)\s*$/', $b, $m)) {
                    $q = (float) $m[1];
                }
            }
            if (isset(self::LANGUAGES[$code]) && $q > $bestQ) {
                [$best, $bestQ] = [$code, $q];
            }
        }
        return $best;
    }

    /** Translated, as HTML: {name} values are escaped, {!name} values are inserted as they are. */
    public function __invoke(string $message, array $vars = []): string
    {
        return $this->render($message, $vars, true);
    }

    /** Translated, as plain text (for flash messages, exceptions, JSON): escape it where it is output. */
    public function plain(string $message, array $vars = []): string
    {
        return $this->render($message, $vars, false);
    }

    /** True when this language has its own text for the message (English always does). */
    public function has(string $message): bool
    {
        return $this->lang === 'en' || isset($this->messages[$message]);
    }

    /** @return array<string, string> the translations admin.js needs (empty for English) */
    public function js(): array
    {
        $out = [];
        foreach (self::JS as $key) {
            if (isset($this->messages[$key])) {
                $out[$key] = $this->messages[$key];
            }
        }
        return $out;
    }

    private function render(string $message, array $vars, bool $html): string
    {
        $text = $this->messages[$message] ?? $message;
        if (str_contains($text, '|') && array_key_exists('n', $vars)) {
            $forms = explode('|', $text, 2);
            $text = (int) $vars['n'] === 1 ? $forms[0] : $forms[1];
        }
        return (string) preg_replace_callback('/\{(!?)([a-z_]+)\}/', static function (array $m) use ($vars, $html): string {
            if (!array_key_exists($m[2], $vars)) {
                return $m[0];
            }
            $value = (string) $vars[$m[2]];
            return $html && $m[1] === '' ? Html::escape($value) : $value;
        }, $text);
    }
}
