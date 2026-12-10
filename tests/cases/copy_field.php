<?php

declare(strict_types=1);

use Lou\Admin\CopyField;

test('copy fields: the box and its Copy button share one .field-row; values are escaped, bad ids refused', function () {
    $v = CopyField::value('site-url', 'https://example.com/?a=1&b="2"', 'Site address', 'Copy');
    check($v === '<div class="field-row"><input class="code" id="site-url" readonly value="https://example.com/?a=1&amp;b=&quot;2&quot;" aria-label="Site address" data-select>'
        . '<button class="btn" type="button" data-copy="site-url">Copy</button></div>', $v);
    contains(CopyField::value('t', 'x', 'Token', 'Copy token', true), '<button class="btn btn-primary" type="button" data-copy="t">Copy token</button>');

    $one = CopyField::text('cmd', 'echo <hi>', 'Copy the command', 'Copy');
    check($one === '<div class="field-row field-row-top"><pre class="code wrap" id="cmd">echo &lt;hi&gt;</pre>'
        . '<button class="btn" type="button" data-copy="cmd" aria-label="Copy the command">Copy</button></div>', $one);
    contains(CopyField::text('json', "{\n  \"a\": 1\n}", 'Copy', 'Copy'), '<pre class="code" id="json">', 'multi-line text keeps its lines and does not wrap');

    foreach (['a"b', '1abc', 'Snip', ''] as $bad) {
        try {
            CopyField::value($bad, 'x', 'L', 'Copy');
            check(false, "refused $bad");
        } catch (InvalidArgumentException) {
        }
    }
});

test('copy fields: every Copy button on the admin pages sits in a .field-row next to its box, and inputs are as tall as buttons', function () {
    [$admin] = admin_setup();
    $html = ['headers' => ['accept' => 'text/html']];
    foreach (['assistants', 'search-engines', 'security', 'maintenance', 'code'] as $route) {
        $body = $admin->handle(admin_req('GET', $route, [], $html))->body;
        check(!preg_match('/class="[^"]*\b(snippet|copy-field|btn-copy)(?=[\s"])/', $body), "$route: no old copy box markup");
        preg_match_all('/<button [^>]*data-copy="([a-z0-9-]+)"/', $body, $buttons);
        check($buttons[1] !== [], "$route has a Copy button");
        foreach ($buttons[1] as $id) {
            $row = '/<div class="field-row[^"]*"><(?:input|pre)\b[^>]*\bid="' . $id . '"(?:(?!<div).)*?<button [^>]*data-copy="' . $id . '"[^>]*>[^<]*<\/button><\/div>/s';
            check((bool) preg_match($row, $body), "$route: $id and its button share a row");
        }
    }
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/stubs/_lou/admin.css');
    contains($css, 'input,textarea,select{font:inherit;line-height:1.4;padding:.38rem .55rem;', 'fields have the line height and padding of .btn');
    contains($css, '.btn{font:inherit;display:inline-flex;align-items:center;gap:.35rem;padding:.38rem .85rem;border:1px solid var(--accent);border-radius:var(--radius);background:var(--btn-bg);color:var(--accent);cursor:pointer;text-decoration:none;line-height:1.4;');
    contains($css, '.field-row{display:flex;align-items:stretch;');
    $p = CopyField::prose('prompt', "Line one <b>\nLine two", 'Copy the prompt', 'Copy');
    check($p === '<div class="copy-block"><pre class="code wrap" id="prompt">Line one &lt;b&gt;' . "\n" . 'Line two</pre><button class="btn" type="button" data-copy="prompt" aria-label="Copy the prompt">Copy</button></div>', $p);
});
