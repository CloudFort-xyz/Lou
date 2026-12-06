<?php
/**
 * Shared bits of the Media screens (media.php, media-item.php, media-cleanup.php). Returns helpers:
 *   $m['thumb']($item, $self, $class)  a thumbnail (<img> from the draft, or a tile with the file type's icon)
 *   $m['types']                         type key => plural name, for the filters
 *   $m['type']($item)                   the singular name of an item's type
 *   $m['uses']($n)                      the "Used in n places" / "Unused" badge
 *
 * @var callable $e
 * @var Lou\Admin\I18n $t
 */
use Lou\Admin\MediaLibrary;

// small stroke icons per type (24×24, currentColor), so a PDF, a video or a spreadsheet can be told apart at a glance
$glyphs = [
    'video'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M10 9l5 3-5 3z"/>',
    'audio'    => '<path d="M9 18V6l10-2v12"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="16" r="2"/>',
    'pdf'      => '<path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4"/><path d="M8.5 15.5h7M8.5 12h7"/>',
    'document' => '<path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4"/><path d="M9 12h6M9 15h6M9 18h4"/>',
    'archive'  => '<path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4"/><path d="M11 6h1M11 8h1M11 10h1M10.5 12.5h2v3h-2z"/>',
    'other'    => '<path d="M14 3H6v18h12V7z"/><path d="M14 3v4h4"/>',
    'image'    => '<rect x="3" y="4" width="18" height="16" rx="1"/><circle cx="9" cy="10" r="2"/><path d="M3 18l5-5 4 4 3-3 6 6"/>',
];
$typeNames = [
    'image' => $t->plain('Images'), 'video' => $t->plain('Videos'), 'audio' => $t->plain('Audio'), 'pdf' => $t->plain('PDFs'),
    'document' => $t->plain('Documents'), 'archive' => $t->plain('Archives'), 'other' => $t->plain('Other'),
];
$typeName = [
    'image' => $t->plain('Image'), 'video' => $t->plain('Video'), 'audio' => $t->plain('Audio'), 'pdf' => $t->plain('PDF'),
    'document' => $t->plain('Document'), 'archive' => $t->plain('Archive'), 'other' => $t->plain('File'),
];

return [
    'types' => $typeNames,
    'type'  => static fn (array $i): string => $typeName[$i['type']] ?? $typeName['other'],
    'thumb' => static function (array $i, string $self, string $class = 'media-thumb') use ($e, $glyphs): string {
        if ($i['type'] === 'image' && $i['ext'] !== 'svg' && $i['size'] <= 32 * 1024 * 1024) {
            return '<img class="' . $class . '" src="' . $self . '?r=media-file&amp;src=' . $e(rawurlencode($i['src'])) . '" alt="" loading="lazy" decoding="async"'
                . ($i['width'] ? ' width="' . (int) $i['width'] . '" height="' . (int) $i['height'] . '"' : '') . '>';
        }
        return '<span class="' . $class . ' media-tile media-tile-' . $e($i['type']) . '"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . ($glyphs[$i['type']] ?? $glyphs['other']) . '</svg><span>' . $e(strtoupper($i['ext'])) . '</span></span>';
    },
    'uses'  => static fn (int $n): string => $n === 0
        ? '<span class="badge badge-warn">' . $t('Unused') . '</span>'
        : '<span class="badge badge-muted">' . $t('Used in {n} place|Used in {n} places', ['n' => $n]) . '</span>',
    'size'  => static fn (int $bytes): string => MediaLibrary::size($bytes),
];
