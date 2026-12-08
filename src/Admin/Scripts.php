<?php

declare(strict_types=1);

namespace Lou\Admin;

/**
 * Which admin scripts a page needs besides admin.js, which every page gets. Each one only wires up the elements
 * it looks for, so a page gets it only when its HTML has one of them (no build step, no loader in the browser).
 * The order is the order they load in: admin-fields.js uses rich.js, admin-editor.js uses admin-media.js.
 */
final class Scripts
{
    /** script => markers in the page's HTML */
    public const OPTIONAL = [
        'rich.js'         => ['data-rich=', 'class="editor"'],
        'admin-fields.js' => ['data-rich=', 'class="list-field', 'data-reorder'],
        'admin-media.js'  => ['data-media-pick', 'data-image-slot', 'data-media-upload', 'data-media-folders'],
        'admin-editor.js' => ['class="editor"'],
    ];

    /** @return list<string> the optional scripts this page's HTML needs, in load order */
    public static function for(string $html): array
    {
        $out = [];
        foreach (self::OPTIONAL as $script => $markers) {
            foreach ($markers as $m) {
                if (str_contains($html, $m)) {
                    $out[] = $script;
                    break;
                }
            }
        }
        if (in_array('admin-editor.js', $out, true) && !in_array('admin-media.js', $out, true)) {
            array_splice($out, (int) array_search('admin-editor.js', $out, true), 0, ['admin-media.js']);
        }
        return $out;
    }
}
