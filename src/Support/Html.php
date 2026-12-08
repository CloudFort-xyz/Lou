<?php

declare(strict_types=1);

namespace Lou\Support;

/**
 * Small allow-list sanitiser for rich-text fields. Content is trusted-ish
 * (written by admins or LLMs), but this keeps scripts, styles and event
 * handlers out of the built HTML no matter who wrote it.
 */
final class Html
{
    private const TAGS = [
        'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'h2' => [], 'h3' => [], 'h4' => [],
        'blockquote' => [], 'a' => ['href', 'title', 'target', 'rel'], 'span' => ['class'],
        // code samples and simple tables, for documentation and technical pages
        'code' => ['class'], 'pre' => [], 'hr' => [],
        'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => ['scope'], 'td' => [],
    ];

    /**
     * A link to a page of the site by its id ("page:contact", "page:news/launch#details"): the page shows the page's address in
     * its own language (View::html), so the link follows slug changes. Allowed in rich text and HTML fields.
     */
    public const PAGE_LINK = '#^page:([A-Za-z0-9_\-/:~]+)(\#[A-Za-z0-9_\-]*)?$#';

    /** Addresses a link may point to: the web, e-mail, phone, the site itself, an anchor or a page id. */
    private const HREF = '#^\s*(https?:|mailto:|tel:|/|\#|page:[A-Za-z0-9_\-/:~]+(\#[A-Za-z0-9_\-]*)?\s*$)#i';

    /** Blocks of rich text: when any of them is there, loose text between them becomes a paragraph of its own. */
    private const BLOCKS = ['p', 'ul', 'ol', 'h2', 'h3', 'h4', 'blockquote', 'pre', 'hr', 'table'];

    /** Classes rich text may keep: a code sample's language and syntax highlighting tokens. */
    private const CLASS_PATTERN = '/^(language|hl)-[a-z0-9-]{1,30}$/';

    /**
     * The wider allow-list of HTML fields (type "html"): layout and media elements with class, id, aria-* and data-*
     * attributes, for embeds of structured markup. Scripts, styles, frames, forms, event handlers, style attributes
     * and javascript:/data: URLs never pass; images and media load only from /assets/ or https://.
     */
    private const MARKUP_TAGS = [
        'div' => [], 'section' => [], 'article' => [], 'aside' => [], 'header' => [], 'footer' => [], 'nav' => [],
        'figure' => [], 'figcaption' => [], 'h1' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
        'p' => [], 'br' => [], 'hr' => [], 'span' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [],
        's' => [], 'small' => [], 'mark' => [], 'sub' => [], 'sup' => [], 'abbr' => [], 'cite' => [], 'q' => ['cite'],
        'kbd' => [], 'code' => [], 'pre' => [], 'blockquote' => ['cite'], 'address' => [], 'time' => ['datetime'],
        'ul' => [], 'ol' => ['start', 'reversed'], 'li' => [], 'dl' => [], 'dt' => [], 'dd' => [],
        'details' => ['open'], 'summary' => [],
        'table' => [], 'caption' => [], 'colgroup' => ['span'], 'col' => ['span'], 'thead' => [], 'tbody' => [], 'tfoot' => [],
        'tr' => [], 'th' => ['scope', 'colspan', 'rowspan'], 'td' => ['colspan', 'rowspan'],
        'a' => ['href', 'target', 'rel', 'hreflang', 'download'],
        'img' => ['src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding'],
        'picture' => [], 'source' => ['src', 'srcset', 'sizes', 'type', 'media', 'width', 'height'],
        'video' => ['src', 'poster', 'controls', 'muted', 'loop', 'playsinline', 'autoplay', 'preload', 'width', 'height'],
        'audio' => ['src', 'controls', 'muted', 'loop', 'preload'], 'track' => ['src', 'kind', 'srclang', 'label', 'default'],
    ];
    /** Attributes every element of an HTML field may have (data-lou-* and data-embed* are Lou's own hooks: never). */
    private const MARKUP_ATTRS = ['class', 'id', 'title', 'lang', 'dir', 'role', 'hidden'];
    /** Removed with their content (everything else unknown is unwrapped, keeping its text). */
    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'form', 'input', 'button',
        'select', 'textarea', 'base', 'meta', 'link', 'svg', 'math', 'frame', 'frameset', 'applet', 'portal'];

    public static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * Plain text from a value that may carry pasted markup: removes HTML tags and comments, keeps everything else.
     * Unlike strip_tags(), a "<" that doesn't open a tag stays as text, so "<1%", "a < b" and "<3" survive.
     * A tag is "<" + letter (or "/" + letter, "!" or "?") up to the next ">". Plain text is escaped on output anyway.
     */
    public static function stripTags(string $s): string
    {
        if (!str_contains($s, '<')) {
            return $s;
        }
        $s = (string) preg_replace('/<!--.*?(?:-->|$)/s', '', $s);
        return (string) preg_replace('#<(?:/?[a-z][^<>]*|[!?][^<>]*)>#i', '', $s);
    }

    /**
     * Whether an SVG can be shown without running anything: no script, foreignObject, iframe, embed or object element
     * (with or without a namespace prefix, such as <x:script>), no on…= event handler, no javascript: or vbscript:
     * address (also when written with character references or with spaces and tabs inside), no DTD or entities.
     */
    public static function svgIsSafe(string $svg): bool
    {
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $svg)) {
            return false;
        }
        // character references are decoded by the XML parser: check what the browser will see
        $text = html_entity_decode($svg, ENT_QUOTES | ENT_XML1 | ENT_HTML5, 'UTF-8');
        if (preg_match('/<\s*(?:[a-z0-9_.-]+:)?(?:script|foreignobject|iframe|embed|object|handler|listener)\b/i', $text)
            || preg_match('/[\s"\'\/](?:[a-z0-9_.-]+:)?on[a-z]+\s*=/i', $text)) {
            return false;
        }
        // URL schemes ignore tabs, newlines and other control characters inside them
        return !preg_match('/(?:java|vb)script:/i', (string) preg_replace('/[\x00-\x20]+/', '', $text));
    }

    public static function sanitise(string $html): string
    {
        return self::run($html, false);
    }

    /** Sanitises an HTML field (see MARKUP_TAGS). */
    public static function markup(string $html): string
    {
        return self::run($html, true);
    }

    private static function run(string $html, bool $wide): string
    {
        if (trim($html) === '') {
            return '';
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="lou-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $doc->getElementById('lou-root');
        if ($root === null) {
            return self::escape(strip_tags($html));
        }
        if ($wide) {
            self::cleanWide($root);
        } else {
            self::clean($root);
            self::dropEmpty($root);
            self::wrapLoose($root);
        }

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }
        return $out;
    }

    private static function clean(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'template'], true)) {
                    $node->removeChild($child);
                    continue;
                }
                if ($tag === 'div' && $node instanceof \DOMElement && in_array(strtolower($node->tagName), ['div', 'li', 'blockquote', 'td', 'th'], true)
                    && !self::hasBlock($child)) {
                    // a line typed in an editor (browsers make each new line a <div>): a paragraph, not text run into the next line
                    $child = self::rename($child, 'p');
                    $tag = 'p';
                } elseif (!isset(self::TAGS[$tag])) {
                    // unwrap unknown elements, keep their text
                    self::clean($child);
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }
                foreach (iterator_to_array($child->attributes) as $attr) {
                    if (!in_array($attr->name, self::TAGS[$tag], true)) {
                        $child->removeAttribute($attr->name);
                    }
                }
                if ($child->hasAttribute('class')) {
                    $classes = array_filter(preg_split('/\s+/', trim($child->getAttribute('class'))) ?: [],
                        fn (string $c): bool => (bool) preg_match(self::CLASS_PATTERN, $c));
                    if ($classes === []) {
                        $child->removeAttribute('class');
                    } else {
                        $child->setAttribute('class', implode(' ', array_values($classes)));
                    }
                }
                if ($tag === 'span' && !$child->hasAttributes()) {
                    // a bare <span> (left by pasting or by a browser joining two lines) means nothing: keep its content
                    self::clean($child);
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }
                if ($tag === 'a') {
                    $href = trim($child->getAttribute('href'));
                    if ($href !== '' && !preg_match(self::HREF, $href)) {
                        $child->removeAttribute('href');
                    }
                    if ($child->getAttribute('target') === '_blank') {
                        $child->setAttribute('rel', 'noopener noreferrer');
                    }
                }
                self::clean($child);
            } elseif ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                $node->removeChild($child);
            }
        }
    }

    private static function cleanWide(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, self::DROP, true)) {
                    $node->removeChild($child);
                    continue;
                }
                if (!isset(self::MARKUP_TAGS[$tag])) {
                    self::cleanWide($child);
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }
                foreach (iterator_to_array($child->attributes) as $attr) {
                    $name = strtolower($attr->name);
                    $ok = in_array($name, self::MARKUP_TAGS[$tag], true) || in_array($name, self::MARKUP_ATTRS, true)
                        || (bool) preg_match('/^aria-[a-z]+$/', $name)
                        || ((bool) preg_match('/^data-[a-z0-9-]+$/', $name) && !str_starts_with($name, 'data-lou') && !str_starts_with($name, 'data-embed'));
                    $value = $attr->value;
                    if ($ok && in_array($name, ['href', 'cite'], true)) {
                        $ok = trim($value) === '' || (bool) preg_match(self::HREF, $value);
                    }
                    if ($ok && in_array($name, ['src', 'poster'], true)) {
                        $ok = self::mediaUrl($value);
                    }
                    if ($ok && $name === 'srcset') {
                        foreach (explode(',', $value) as $candidate) {
                            $ok = $ok && self::mediaUrl((string) (preg_split('/\s+/', trim($candidate))[0] ?? ''));
                        }
                    }
                    if (!$ok) {
                        $child->removeAttribute($attr->name);
                    }
                }
                if ($tag === 'a' && $child->getAttribute('target') === '_blank') {
                    $child->setAttribute('rel', 'noopener noreferrer');
                }
                self::cleanWide($child);
            } elseif ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                $node->removeChild($child);
            }
        }
    }

    private static function rename(\DOMElement $el, string $tag): \DOMElement
    {
        $new = $el->ownerDocument->createElement($tag);
        while ($el->firstChild) {
            $new->appendChild($el->firstChild);
        }
        $el->parentNode->replaceChild($new, $el);
        return $new;
    }

    private static function hasBlock(\DOMElement $el): bool
    {
        foreach ($el->getElementsByTagName('*') as $d) {
            if (in_array(strtolower($d->tagName), [...self::BLOCKS, 'h1', 'h5', 'h6', 'div', 'section', 'article', 'li'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Formatting with nothing in it goes (a pasted document's empty <b></b>, an empty paragraph left by an editor):
     * an empty inline element becomes the space it held, an empty paragraph (or one with only line breaks) is removed.
     */
    private static function dropEmpty(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            self::dropEmpty($child);
            $tag = strtolower($child->tagName);
            $text = $child->textContent;
            if (in_array($tag, ['b', 'strong', 'i', 'em', 'u', 'span', 'a'], true) && !$child->hasChildNodes()) {
                $node->removeChild($child);
            } elseif (in_array($tag, ['b', 'strong', 'i', 'em', 'u', 'span'], true) && trim($text, " \t\n\r") === '' && $child->getElementsByTagName('*')->length === 0) {
                $node->replaceChild($child->ownerDocument->createTextNode($text === '' ? '' : ' '), $child);
            } elseif ($tag === 'p' && trim($text, " \t\n\r") === '') {
                $only = true;
                foreach ($child->getElementsByTagName('*') as $d) {
                    $only = $only && strtolower($d->tagName) === 'br';
                }
                if ($only) {
                    $node->removeChild($child);
                }
            }
        }
    }

    /**
     * Text next to paragraphs, lists or headings becomes a paragraph of its own ("Line one<p>Line two</p>" → two
     * paragraphs). Text without any block stays as it is, so a field shown inside the template's own <p> keeps working.
     */
    private static function wrapLoose(\DOMElement $root): void
    {
        $blocks = false;
        foreach ($root->childNodes as $c) {
            $blocks = $blocks || ($c instanceof \DOMElement && in_array(strtolower($c->tagName), self::BLOCKS, true));
        }
        if (!$blocks) {
            return;
        }
        $run = [];
        $flush = static function () use (&$run, $root): void {
            $text = '';
            foreach ($run as $n) {
                $text .= $n instanceof \DOMElement && strtolower($n->tagName) !== 'br' ? 'x' : $n->textContent;
            }
            if (trim($text, " \t\n\r") !== '') {
                while ($run && ($last = end($run)) instanceof \DOMElement && strtolower($last->tagName) === 'br') {
                    $root->removeChild(array_pop($run)); // the line break that ended the line goes with it
                }
                while ($run && !$run[0] instanceof \DOMElement && trim($run[0]->textContent, " \t\n\r") === '') {
                    array_shift($run);
                }
                $p = $root->ownerDocument->createElement('p');
                $root->insertBefore($p, $run[0]);
                foreach ($run as $n) {
                    $p->appendChild($n);
                }
            }
            $run = [];
        };
        foreach (iterator_to_array($root->childNodes) as $c) {
            if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), self::BLOCKS, true)) {
                $flush();
            } else {
                $run[] = $c;
            }
        }
        $flush();
    }

    /** Media in HTML fields loads from the site's own files or over https, never from data: or javascript: URLs. */
    private static function mediaUrl(string $url): bool
    {
        $url = trim($url);
        return (str_starts_with($url, '/') && !str_starts_with($url, '//')) || (bool) preg_match('#^https://[^\s"\'<>]+$#i', $url);
    }
}
