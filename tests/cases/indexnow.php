<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Build\IndexNow;
use Lou\Http\HttpClient;
use Lou\Support\Fs;

/** Records requests and answers with a fixed status (or throws). */
final class FakeIndexNowHttp implements HttpClient
{
    /** @var list<array{method: string, url: string, headers: array, body: ?string}> */
    public array $requests = [];

    public function __construct(public int $status = 200, public bool $fail = false)
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        if ($this->fail) {
            throw new \Lou\LouException('connection refused');
        }
        return ['status' => $this->status, 'body' => ''];
    }
}

/** An install with a real-looking site address and IndexNow on (or off). */
function indexnow_install(bool $on = true, string $key = '0123456789abcdef0123456789abcdef'): string
{
    $root = install();
    Fs::writeJson("$root/var/settings.json", ['base_url' => 'https://www.acme.test', 'indexnow' => ['enabled' => $on, 'key' => $key]]);
    return $root;
}

test('indexnow: off by default; no key file and nothing sent', function () {
    $root = install();
    $http = new FakeIndexNowHttp();
    $r = (new Builder(new App($root), $http))->build();
    editJson("$root/site/content/pages/about/en.json", fn ($d) => ['title' => 'About Acme'] + $d);
    $r = (new Builder(new App($root), $http))->build();
    check($http->requests === [] && $r['indexnow'] === null, 'IndexNow is opt-in');
    check(glob("$root/public/*.txt") === [] || glob("$root/public/*.txt") === ["$root/public/robots.txt"], 'no key file');
});

test('indexnow: live builds publish the key file and send new, changed and moved pages once', function () {
    $root = indexnow_install();
    $http = new FakeIndexNowHttp(202);
    $r = (new Builder(new App($root), $http))->build();
    check(file_get_contents("$root/public/0123456789abcdef0123456789abcdef.txt") === '0123456789abcdef0123456789abcdef', 'key file');
    check($http->requests === [] && $r['indexnow'] === null, 'the first build has nothing to compare with, so nothing is sent');

    editJson("$root/site/content/pages/about/en.json", fn ($d) => ['description' => 'All about the people at Acme and how they work together.'] + $d);
    editJson("$root/site/content/pages/services/hu.json", fn ($d) => ['slug' => 'szolgaltatasaink'] + $d);
    $r = (new Builder(new App($root), $http))->build();
    check(count($http->requests) === 1, 'one request');
    $req = $http->requests[0];
    check($req['method'] === 'POST' && $req['url'] === IndexNow::ENDPOINT, json_encode($req));
    contains($req['headers']['Content-Type'], 'application/json');
    $body = json_decode((string) $req['body'], true);
    check($body['host'] === 'www.acme.test' && $body['key'] === '0123456789abcdef0123456789abcdef', (string) $req['body']);
    check($body['keyLocation'] === 'https://www.acme.test/0123456789abcdef0123456789abcdef.txt', (string) $req['body']);
    sort($body['urlList']);
    check($body['urlList'] === ['https://www.acme.test/en/about-us/', 'https://www.acme.test/szolgaltatasaink/', 'https://www.acme.test/szolgaltatasok/'],
        'the changed page, the renamed page and its old address: ' . json_encode($body['urlList']));
    check($r['indexnow']['ok'] === true && $r['indexnow']['count'] === 3, json_encode($r['indexnow']));
    check(!is_file("$root/var/indexnow-queue.json"), 'the queue is emptied after a success');

    $r = (new Builder(new App($root), $http))->build();
    check(count($http->requests) === 1 && $r['indexnow'] === null, 'an unchanged rebuild sends nothing');
});

test('indexnow: failures keep the addresses queued, never fail the build, and retry next time', function () {
    $root = indexnow_install();
    (new Builder(new App($root)))->build();
    editJson("$root/site/content/pages/about/en.json", fn ($d) => ['title' => 'About Acme'] + $d);
    $down = new FakeIndexNowHttp(200, true);
    $r = (new Builder(new App($root), $down))->build();
    check($r['indexnow']['ok'] === false && str_contains($r['indexnow']['message'], 'connection refused'), json_encode($r['indexnow']));
    check(is_file("$root/public/en/about-us/index.html"), 'the build still went live');

    editJson("$root/site/content/pages/contact/en.json", fn ($d) => ['title' => 'Contact Acme'] + $d);
    $limited = new FakeIndexNowHttp(429);
    $r = (new Builder(new App($root), $limited))->build();
    contains($r['indexnow']['message'], 'HTTP 429');
    check(count(json_decode((string) $limited->requests[0]['body'], true)['urlList']) === 2, 'the queued address goes along with the new one');

    $ok = new FakeIndexNowHttp(200);
    (new Builder(new App($root), $ok))->build();   // nothing changed, but the queue is still waiting
    check(count($ok->requests) === 1 && count(json_decode((string) $ok->requests[0]['body'], true)['urlList']) === 2, 'retried on the next build');
    check((new IndexNow(new App($root)))->status()['ok'] === true, 'status shows the success');
});

test('indexnow: hidden pages are not announced, an invalid key or the example address sends nothing', function () {
    $root = indexnow_install();
    (new Builder(new App($root)))->build();
    editJson("$root/site/content/pages/thank-you/en.json", fn ($d) => ['title' => 'Thanks!'] + $d);
    $http = new FakeIndexNowHttp();
    (new Builder(new App($root), $http))->build();
    check($http->requests === [], 'a noindex page is not sent');

    $bad = indexnow_install(true, '../../etc/passwd');
    $http = new FakeIndexNowHttp();
    (new Builder(new App($bad), $http))->build();
    check(!(new IndexNow(new App($bad)))->enabled() && glob("$bad/public/*passwd*") === [], 'a malformed key turns it off');

    $ex = install();
    Fs::writeJson("$ex/var/settings.json", ['indexnow' => ['enabled' => true, 'key' => '0123456789abcdef0123456789abcdef']]);
    $ix = new IndexNow(new App($ex), $http);
    $ix->queue(['https://example.com/']);
    check($ix->send()['ok'] === false && $http->requests === [], 'nothing goes out while the site address is the example');
});

test('admin: Settings → Search engines turns IndexNow on with a new key, publishes the key file and can send all pages', function () {
    [$admin, $session, $app, $db] = admin_setup();
    $admin->handle(admin_req('POST', 'settings', ['base_url' => 'https://www.acme.test']));
    $admin = new \Lou\Admin\AdminApp(new App($app->root), $db, $session);   // the next request sees the new address
    $r = $admin->handle(admin_req('GET', 'search-engines', [], ['headers' => ['accept' => 'text/html']]));
    contains($r->body, 'id="search-engines"');
    check(!str_contains($admin->handle(admin_req('GET', 'settings', [], ['headers' => ['accept' => 'text/html']]))->body, 'id="search-engines"'), 'it has its own page now');
    contains($r->body, 'https://www.acme.test/sitemap.xml');
    contains($r->body, 'search.google.com/search-console');

    $admin->handle(admin_req('POST', 'indexnow', ['enabled' => '1']));
    $ix = new IndexNow(new App($app->root));
    check($ix->enabled() && preg_match('/^[a-f0-9]{32}$/', $ix->settings()['key']), json_encode($ix->settings()));
    $key = $ix->settings()['key'];
    check(is_file($app->outputDir() . "/$key.txt"), 'turning it on rebuilds with the key file');

    $admin->handle(admin_req('POST', 'indexnow', ['enabled' => '0']));
    $ix = new IndexNow(new App($app->root));
    check(!$ix->enabled() && $ix->settings()['key'] === $key, 'turning it off keeps the key for later');
    check(!is_file($app->outputDir() . "/$key.txt"), 'and removes the key file');
    $r = $admin->handle(admin_req('GET', 'search-engines', [], ['headers' => ['accept' => 'text/html']]));
    check(!str_contains($r->body, 'Send all pages now'), 'the send button shows only while it is on');

    $editor = admin_setup('editor')[0];
    check($editor->handle(admin_req('POST', 'indexnow', ['enabled' => '1']))->status === 403, 'admins only');

    $all = IndexNow::allPages(\Lou\Content\Site::load(new App($app->root)));
    check(in_array('https://www.acme.test/en/about-us/', $all, true) && !in_array('https://www.acme.test/en/thank-you/', $all, true), json_encode($all));
});
