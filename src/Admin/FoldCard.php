<?php

declare(strict_types=1);

namespace Lou\Admin;

/**
 * A settings section that folds away, Wordfence style: a card that shows its title, a status badge and a one-line
 * summary, and opens to show the settings. It is a native <details>, so it works without JavaScript; admin.js opens
 * the card a #link points at, remembers which cards were left open on each page, and runs the "Expand all" button
 * of views/_fold-cards.php.
 *
 *   <?= FoldCard::open('csp', $t('Security policy'), $t('What browsers may load'), [$t('Strict'), 'ok']) ?>
 *     ...the settings...
 *   <?= FoldCard::close() ?>
 *
 * Titles, summaries and badge texts are HTML (what $t returns); escape any value in them first.
 */
final class FoldCard
{
    /** Badge looks: green, amber, red or grey (admin.css .badge, .badge-warn, .badge-err, .badge-muted). */
    public const KINDS = ['ok' => 'badge', 'warn' => 'badge badge-warn', 'err' => 'badge badge-err', 'muted' => 'badge badge-muted'];

    /**
     * @param array{0: string, 1: string}|null $badge [text, kind]: a short status such as "On", "Off" or "Strict"
     * @param bool $open start open (until the person closes it; admin.js remembers that)
     */
    public static function open(string $id, string $title, string $summary = '', ?array $badge = null, bool $open = false): string
    {
        if (!preg_match('/^[a-z][a-z0-9-]*$/', $id)) {
            throw new \InvalidArgumentException("Bad section id: $id");
        }
        $badgeHtml = '';
        if ($badge !== null) {
            $class = self::KINDS[$badge[1]] ?? throw new \InvalidArgumentException("Unknown badge kind: {$badge[1]}");
            $badgeHtml = ' <span class="' . $class . '">' . $badge[0] . '</span>';
        }
        return '<details class="widget settings-section fold-card" id="' . $id . '"' . ($open ? ' open data-open' : '') . '>'
            . '<summary><span class="fold-card-head"><h2>' . $title . '</h2>' . $badgeHtml . '</span>'
            . ($summary !== '' ? '<span class="fold-card-sum">' . $summary . '</span>' : '')
            . '</summary><div class="fold-card-body">';
    }

    public static function close(): string
    {
        return '</div></details>';
    }
}
