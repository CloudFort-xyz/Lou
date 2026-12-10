<?php

declare(strict_types=1);

use Lou\App;
use Lou\Build\Builder;
use Lou\Env;
use Lou\Integrations;
use Lou\LouException;
use Lou\Plugin\Forms\FormProcessor;
use Lou\Plugin\Manager;
use Lou\Plugin\Plugins;
use Lou\Plugin\Newsletter\Subscribe;
use Lou\Settings;

/** forms_setup() with a newsletter form and the subscribe action of this plugin. @return array{0: FormProcessor, 1: Lou\Db\Database, 2: FakeHttp} */
function newsletter_setup(array $form, array $env): array
{
    [, $db, $http, $mailer, $app, $envObj] = forms_setup(['newsletter' => $form], $env);
    $integrations = new Integrations($app, $envObj, $http);
    $integrations->useMailer($mailer);
    return [new FormProcessor($app, $db, $integrations, null, ['subscribe' => new Subscribe()]), $db, $http];
}

test('newsletter: Mailchimp subscribe upserts a pending member', function () {
    $nl = ['fields' => ['email' => 'required|email', 'name' => 'max:100'], 'actions' => [['store'], ['subscribe', 'provider' => 'mailchimp', 'list' => 'L1']]];
    [$p, $db, $http] = newsletter_setup($nl, ['mailchimp_key' => 'abc123-us21']);
    $p->handle(post(['form' => 'newsletter', 'lang' => 'hu', 'email' => 'Kati@Example.com', 'name' => 'Kiss Kati']));
    $r = $http->requests[0];
    check($r['method'] === 'PUT', 'PUT expected');
    check($r['url'] === 'https://us21.api.mailchimp.com/3.0/lists/L1/members/' . md5('kati@example.com'), $r['url']);
    check($r['headers']['Authorization'] === 'Basic ' . base64_encode('lou:abc123-us21'), 'auth');
    $b = json_decode((string) $r['body'], true);
    check($b['status_if_new'] === 'pending' && $b['merge_fields'] === ['FNAME' => 'Kiss', 'LNAME' => 'Kati'] && $b['language'] === 'hu', (string) $r['body']);
    check($db->run('SELECT status FROM subscribers')->fetchColumn() === 'synced', 'subscriber synced');
});

test('newsletter: MailerLite subscribe adds to the group', function () {
    $nl = ['fields' => ['email' => 'required|email'], 'actions' => [['store'], ['subscribe', 'provider' => 'mailerlite', 'group' => '42']]];
    [$p, , $http] = newsletter_setup($nl, ['mailerlite_key' => 'ml-key']);
    $p->handle(post(['form' => 'newsletter', 'lang' => 'en', 'email' => 'a@b.com']));
    $r = $http->requests[0];
    check($r['url'] === 'https://connect.mailerlite.com/api/subscribers' && $r['headers']['Authorization'] === 'Bearer ml-key', 'request');
    check(json_decode((string) $r['body'], true) === ['email' => 'a@b.com', 'groups' => ['42']], (string) $r['body']);
});

test('newsletter: without the plugin a subscribe action fails and says so; with it the site turns it on by itself', function () {
    $nl = ['fields' => ['email' => 'required|email'], 'actions' => [['store'], ['subscribe', 'provider' => 'mailerlite', 'group' => '42']]];
    [$p, $db] = forms_setup(['newsletter' => $nl], ['mailerlite_key' => 'ml-key']);
    $p->handle(post(['form' => 'newsletter', 'lang' => 'en', 'email' => 'a@b.com']));
    check($db->run('SELECT status FROM submissions')->fetchColumn() === 'partial', 'stored, the action failed');
    contains((string) $db->run('SELECT results FROM submissions')->fetchColumn(), 'needs the Newsletter plugin');

    // a site with a subscribe action gets Newsletter on the first run, also after Forms was turned on by an earlier Lou
    $root = install();
    $cfg = require "$root/site/config.php";
    $cfg['forms']['newsletter'] = $nl;
    file_put_contents("$root/site/config.php", '<?php return ' . var_export($cfg, true) . ';');
    Plugins::installSeed(new App($root), 'forms');   // as an earlier Lou 0.11 left it
    Lou\Support\Fs::writeJson("$root/var/settings.json", ['plugins' => ['forms' => ['enabled' => true]]]);
    $app = new App($root);
    check(Plugins::of($app)->isActive('newsletter') && Plugins::of($app)->isActive('forms'), json_encode(Plugins::of($app)->problems()));
    check(in_array('newsletter', Settings::read($app)['plugins_seen'], true), 'remembered');
    $manager = new Manager($app);
    try {
        $manager->disable('newsletter');
        check(false, 'in use');
    } catch (LouException $e) {
        contains($e->getMessage(), 'site/config.php (form newsletter)');
    }
    try {
        $manager->disable('forms');
        check(false, 'Newsletter needs Forms');
    } catch (LouException $e) {
        check(str_contains($e->getMessage(), 'contact.php') || str_contains($e->getMessage(), 'Newsletter'), $e->getMessage());
    }
});

test('newsletter: the example site has no subscribe action, so Newsletter stays off and Subscribers is gone', function () {
    [$admin, , $app] = admin_setup();
    check(!Plugins::of($app)->isEnabled('newsletter') && is_file($app->root . '/plugins/forms/plugin.json'), 'off');
    $html = ['headers' => ['accept' => 'text/html']];
    check($admin->handle(admin_req('GET', 'subscribers', [], $html))->status === 404, 'no Subscribers page');
    check(!str_contains($admin->handle(admin_req('GET', 'dashboard', [], $html))->body, '?r=subscribers'), 'no menu item');
});
