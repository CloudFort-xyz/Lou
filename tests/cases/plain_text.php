<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Content\ChangeList;
use Lou\Content\ContentStore;
use Lou\Support\Fs;
use Lou\Support\Html;

// Plain text fields drop pasted markup, but a "<" that doesn't open a tag is text ("<1%", "a < b", "<3").

test('plain text keeps a "<" that does not open a tag, and drops real tags and comments', function () {
    check(Html::stripTags('<1.2%') === '<1.2%', 'a number after <');
    check(Html::stripTags('a < b > c') === 'a < b > c', 'spaced comparison');
    check(Html::stripTags('x<3 and 5>2') === 'x<3 and 5>2', 'digits after < and >');
    check(Html::stripTags('<= 10 ms, ->, <-') === '<= 10 ms, ->, <-', 'arrows and operators');
    check(Html::stripTags('New <b>lead</b>') === 'New lead', 'tags go');
    check(Html::stripTags('A<br/>B <img src=x onerror=alert(1)>C') === 'AB C', 'void and self-closing tags go');
    check(Html::stripTags('a<!-- note -->b<!doctype html><?php x ?>') === 'ab', 'comments, doctypes and processing instructions go');
    check(Html::stripTags('cut <!-- open') === 'cut ', 'an unclosed comment goes to the end');
    check(Html::stripTags('Tom & Jerry') === 'Tom & Jerry', 'no "<": unchanged');
});

test('the editor saves "<1%" in a text field as text, and the page shows it escaped', function () {
    $root = install();
    $app = new App($root);
    $store = new ContentStore($app);
    $store->setField('home', 'en', 'hero.title', 'text', '<1%');
    check(Fs::readJson("$root/site/content/pages/home/en.json")['fields']['hero']['title'] === '<1%', 'saved as typed');
    $store->setField('home', 'en', 'hero.text', 'text', 'Under <b>1%</b> & a < b');
    check(Fs::readJson("$root/site/content/pages/home/en.json")['fields']['hero']['text'] === 'Under 1% & a < b', 'tags dropped, the rest kept');
    (new Builder($app))->build();
    $html = (string) file_get_contents("$root/public/en/index.html");
    contains($html, '&lt;1%', 'escaped on output');
    contains($html, 'Under 1% &amp; a &lt; b');
    check(!str_contains($html, '<1%'), 'never raw');
});

test('Review shows a changed "<1.2%" as text', function () {
    $item = ChangeList::item('content/pages/home/en.json', 'changed',
        json_encode(['title' => 'Home', 'fields' => ['rate' => '<1.2%']]), json_encode(['title' => 'Home', 'fields' => ['rate' => '<1%']]));
    check(($item['fields'][0]['old'] ?? null) === '<1.2%' && ($item['fields'][0]['new'] ?? null) === '<1%', json_encode($item));
});
