<?php

declare(strict_types=1);

use Lou\App;
use Lou\Bridge\McpServer;
use Lou\Bridge\McpSwitch;
use Lou\Integrations;
use Lou\Env;
use Lou\Problems\ErrorHandler;
use Lou\Problems\ProblemLog;
use Lou\Problems\Redact;
use Lou\Problems\Reporter;
use Lou\Support\Fs;

/** A problem log in a fresh install, at a fixed time. */
function problem_log(?int $now = null): array
{
    ProblemLog::resetNoted();
    $root = install();
    Fs::ensureDir("$root/var");
    return [new ProblemLog($root, $now), $root];
}

function throw_with_secret(string $password): never
{
    throw new RuntimeException('Database is locked');
}

test('problems: redaction takes out emails, IPs, tokens, keys, passwords, query strings and server folders', function () {
    $root = '/home/acme/lou';
    $out = Redact::text("Mail to anna@example.com from 203.0.113.9 and 2001:db8:0:0:1:0:0:1 failed at $root/src/Mail/Mailer.php:12 "
        . 'token lou_a1B2c3D4e5F6g7H8 Bearer abc.def.ghi password=hunter2 key: s3cr3t '
        . 'https://example.com/hook?key=abc&user=anna sha 0123456789abcdef0123456789abcdef0123 '
        . 'apikey Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4zAb7d /var/www/other/site/x.php C:\\Users\\anna\\lou\\x.php', $root);
    foreach (['anna@example.com', '203.0.113.9', '2001:db8', '/home/acme', 'lou_a1B2', 'abc.def.ghi', 'hunter2', 's3cr3t', 'user=anna', '0123456789abcdef0123', 'Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4zAb7d', '/var/www/other', 'Users\\anna'] as $gone) {
        check(!str_contains($out, $gone), "redacted: $gone (got: $out)");
    }
    foreach (['[email]', '[ip]', 'src/Mail/Mailer.php:12', 'lou_[token]', 'Bearer [token]', 'password=[secret]', 'https://example.com/hook?…', '…/x.php'] as $kept) {
        contains($out, $kept, "kept: $kept (got: $out)");
    }
    // Lou's own wording, page paths and slugs stay readable
    $msg = "Path 'site/content/pages/about-our-company-history/en.json' is not allowed for write_site_file";
    check(Redact::text($msg) === $msg, 'nothing to take out');
    check(mb_strlen(Redact::text(str_repeat('a ', 5000))) === Redact::MAX, 'long texts are cut');
});

test('problems: the same problem is grouped and counted, with numbers and quoted values ignored', function () {
    [$log, $root] = problem_log(1_800_000_000);
    $log->record('mcp-refused', 'mcp', "Path 'assets/fonts/a.woff2' is not allowed", ['tool' => 'write_site_file']);
    ProblemLog::resetNoted();
    $log->record('mcp-refused', 'mcp', "Path 'assets/fonts/b.woff2' is not allowed", ['tool' => 'write_site_file']);
    $log->record('mcp-refused', 'mcp', "Path 'x' is not allowed", ['tool' => 'write_site_file']);   // once per process
    $log->record('mcp-refused', 'mcp', "Path 'x' is not allowed", ['tool' => 'upload_site_file']);  // another tool: another group
    $groups = $log->groups();
    check(count($groups) === 2, 'two groups');
    $g = array_values(array_filter($groups, fn ($g) => $g['vars']['tool'] === 'write_site_file'))[0];
    check($g['count'] === 2 && $g['kind'] === 'assistant' && $g['seen'] === false && $g['reported'] === false, 'counted twice, new, not reported');
    contains($g['message'], 'b.woff2', 'the latest message is kept');
    check($log->newCount() === 2, 'badge');
    $line = (string) file_get_contents("$root/var/logs/error.log");
    contains($line, '[assistant] mcp mcp-refused: Path \'assets/fonts/a.woff2\' is not allowed {"tool":"write_site_file"}');

    check($log->markSeen() === 2 && $log->newCount() === 0, 'seen: no badge');
    $log->markReported([$g['id']], 1_800_000_000);
    ProblemLog::resetNoted();
    $log->record('mcp-refused', 'mcp', "Path 'c' is not allowed", ['tool' => 'write_site_file']);
    $again = $log->group($g['id']);
    check($again['count'] === 3 && $again['seen'] === false && $again['reported'] === false, 'it came back: new again and in the next report');
    check($log->newCount() === 1, 'badge again');

    check($log->clear() === 2 && $log->groups() === [] && !is_file("$root/var/logs/error.log") && $log->newCount() === 0, 'cleared');
});

test('problems: error.log moves aside at 1 MB and five files are kept; old groups are dropped', function () {
    [$log, $root] = problem_log();
    Fs::ensureDir("$root/var/logs");
    file_put_contents("$root/var/logs/error.log", str_repeat('x', ProblemLog::ROTATE_BYTES));
    foreach (range(1, ProblemLog::KEEP_FILES) as $i) {
        file_put_contents("$root/var/logs/error.log.$i", "old $i");
    }
    $log->record('php-warning', 'admin', 'Warning: something');
    check(strlen((string) file_get_contents("$root/var/logs/error.log.1")) === ProblemLog::ROTATE_BYTES, 'the full file moved to .1');
    check((string) file_get_contents("$root/var/logs/error.log.2") === 'old 1', 'the others moved up');
    check(!is_file("$root/var/logs/error.log." . (ProblemLog::KEEP_FILES + 1)), 'the oldest was deleted');
    contains((string) file_get_contents("$root/var/logs/error.log"), 'Warning: something', 'a fresh file');

    $old = new ProblemLog($root, time() - (ProblemLog::KEEP_DAYS + 1) * 86400);
    $old->record('php-warning', 'admin', 'Warning: long ago');
    ProblemLog::resetNoted();
    $log->record('php-warning', 'admin', 'Warning: today');
    check(count($log->groups()) === 2 && !str_contains(json_encode($log->groups()), 'long ago'), 'not seen for 90 days: dropped');
});

test('problems: exceptions are logged with a trace of files and functions, never argument values', function () {
    [$log, $root] = problem_log();
    try {
        throw_with_secret('hunter2-password');
    } catch (RuntimeException $e) {
        $log->exception('admin', $e);
    }
    $g = $log->groups()[0];
    check($g['code'] === 'php-error' && $g['kind'] === 'error' && $g['source'] === 'admin', 'an error from the admin');
    contains($g['message'], 'RuntimeException: Database is locked');
    contains($g['detail'], 'throw_with_secret()');
    contains($g['where'], 'tests/cases/problems.php:', 'relative to Lou');
    check(!str_contains(json_encode($g), 'hunter2') && !str_contains(json_encode($g), dirname(__DIR__, 2)), 'no argument values, no server folders');
});

test('problems: PHP warnings and deprecations from an endpoint are noted (not those silenced with @)', function () {
    [$log, $root] = problem_log();
    ErrorHandler::install($root, 'forms');
    try {
        check(ErrorHandler::onError(E_WARNING, 'Undefined array key "x"', __FILE__, 10) === false, 'the CLI still prints it');
        ErrorHandler::onError(E_DEPRECATED, 'Passing null is deprecated', __FILE__, 11);
        $level = error_reporting(0);   // what @ does
        ErrorHandler::onError(E_WARNING, 'silenced', __FILE__, 12);
        error_reporting($level);
    } finally {
        restore_error_handler();
    }
    $codes = array_column($log->groups(), 'code');
    sort($codes);
    check($codes === ['php-deprecated', 'php-warning'], 'a warning and a deprecation: ' . implode(', ', $codes));
    check(!str_contains(json_encode($log->groups()), 'silenced'), '@ is respected');
    contains(json_encode($log->groups()), 'tests\/cases\/problems.php:10', 'file and line');
});

test('problems: assistants\' unknown tools, switched-off tools and refused calls are noted, and report_problem leaves a note', function () {
    ProblemLog::resetNoted();
    [$mcp, $token, $app, $db] = bridge_setup();
    $log = ProblemLog::for($app);
    [, $res] = rpc($mcp, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'upload_font_file', 'arguments' => (object) []]]);
    check(isset($res['error']), 'an unknown tool is still a protocol error');
    $r = call_tool($mcp, $token, 'write_site_file', ['path' => 'assets/fonts/inter.woff2', 'content' => 'wOF2 secret-bytes']);
    check($r['isError'] === true, 'refused');
    $r = call_tool($mcp, $token, 'read_site_file', ['path' => 'content/entries/releases/9-9-9/en.json']);
    check($r['isError'] === true, 'a missing file is still an error for the assistant');
    $r = call_tool($mcp, $token, 'report_problem', ['what' => 'Add the Inter fonts for anna@example.com', 'blocker' => 'No tool uploads .woff2 files', 'tool' => 'write_site_file']);
    check($r['isError'] === false, 'report_problem answers');
    contains($r['content'][0]['text'], 'Site health page');
    (new McpSwitch($app, $db))->configure(['edit' => false], 'bence');
    $r = call_tool(new McpServer(new App($app->root), $db), $token, 'write_site_file', ['path' => 'x.txt', 'content' => 'y']);
    check($r['isError'] === true, 'switched off');

    $by = [];
    foreach ($log->groups('assistant') as $g) {
        $by[$g['code']] = $g;
    }
    check(isset($by['mcp-unknown-tool'], $by['mcp-refused'], $by['mcp-tool-off'], $by['assistant-report']), 'all four noted: ' . implode(', ', array_keys($by)));
    check($by['mcp-unknown-tool']['vars']['tool'] === 'upload_font_file' && $by['mcp-unknown-tool']['vars']['who'] === 'Claude test', 'which tool, which assistant');
    check($by['mcp-refused']['vars']['tool'] === 'write_site_file', 'the refused tool');
    check(!str_contains(json_encode($log->groups()), 'No such file'), 'checking whether a file exists is not a problem');
    check($by['assistant-report']['vars']['note'] === 'Add the Inter fonts for [email]' && $by['assistant-report']['message'] === 'No tool uploads .woff2 files', 'the note, redacted');
    check(!str_contains((string) file_get_contents($app->varDir . '/logs/problems.json'), 'secret-bytes'), 'tool arguments are never stored');
    [, $list] = rpc($mcp, $token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
    check(in_array('report_problem', array_column($list['result']['tools'], 'name'), true), 'report_problem is offered even with editing off');
    contains((string) call_tool($mcp, $token, 'describe_site')['content'][0]['text'], 'report_problem', 'the guide tells assistants to use it');
});

test('problems: the Site health page explains each problem in plain words, with details folded, and admins can mark them seen or clear them', function () {
    ProblemLog::resetNoted();
    [$admin, , $app] = admin_setup();
    $log = ProblemLog::for($app);
    $log->record('mcp-unknown-tool', 'mcp', 'Unknown tool', ['tool' => 'upload_font_file', 'who' => 'Claude']);
    $log->record('form-failed', 'forms', 'RuntimeException: disk full', ['form' => 'contact'], "#0 src/Forms/FormProcessor.php:10 x()", 'src/Forms/FormProcessor.php:99');
    $page = $admin->handle(admin_req('GET', 'site-health', [], ['headers' => ['accept' => 'text/html']]));
    check($page->status === 200, 'page');
    contains($page->body, 'An assistant tried to use a tool Lou doesn’t have: upload_font_file.');
    contains($page->body, 'A message sent with the form contact could not be saved.');
    contains($page->body, 'Lou may be missing something the assistant needed.', 'what to do');
    contains($page->body, '<details class="fold fold-small"><summary>Technical details and reporting</summary>', 'technical details folded');
    contains($page->body, 'https://github.com/Lou-CMS/Lou/issues/new?title=', 'report on GitHub');
    contains($page->body, 'target="_blank" rel="noopener noreferrer"');
    contains($page->body, 'class="count" title="2 new problems"', 'a badge in the menu');
    $errors = $admin->handle(admin_req('GET', 'site-health', [], ['headers' => ['accept' => 'text/html'], 'query' => ['show' => 'assistants']]));
    check(!str_contains($errors->body, 'could not be saved'), 'filter: assistants only');

    $r = $admin->handle(admin_req('POST', 'health-seen', ['show' => 'assistants'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303 && str_contains($r->headers['Location'], 'r=site-health&show=assistants') && $log->newCount() === 0, 'marked seen, back to the same filter');
    contains($page->body, '?r=health-delete', 'each problem can be deleted');
    $one = $log->groups('assistant')[0]['id'];
    $r = $admin->handle(admin_req('POST', 'health-delete', ['id' => $one, 'show' => 'assistants'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303 && $log->group($one) === null && count($log->groups()) === 1, 'one deleted, the other kept');
    $r = $admin->handle(admin_req('POST', 'health-clear', [], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303 && $log->groups() === [], 'cleared');
    contains($admin->handle(admin_req('GET', 'site-health', [], ['headers' => ['accept' => 'text/html']]))->body, 'No problems noted.');

    [$editor] = admin_setup('editor');
    check($editor->handle(admin_req('GET', 'site-health', [], ['headers' => ['accept' => 'text/html']]))->status === 403, 'admins only');
});

test('problems: reporting emails new problems to the chosen address at most once an hour, without the admin address', function () {
    ProblemLog::resetNoted();
    [$admin, , $app] = admin_setup();
    $bad = $admin->handle(admin_req('POST', 'health-reporting', ['email' => 'not-an-address']));
    check($bad->status === 422, 'a bad address is refused');
    $r = $admin->handle(admin_req('POST', 'health-reporting', ['email' => 'dev@example.com', 'assistant' => '0'], ['headers' => ['accept' => 'text/html']]));
    check($r->status === 303, 'saved');
    $app = new App($app->root);
    check(Reporter::settings($app) === ['email' => 'dev@example.com', 'assistant' => false], 'stored in var/settings.json');

    $t0 = 1_800_000_000;
    $log = new ProblemLog($app->root, $t0);
    $log->record('php-error', 'admin', 'RuntimeException: disk full at /home/acme/lou/x', [], '', 'src/x.php:1');
    $log->record('mcp-unknown-tool', 'mcp', 'Unknown tool', ['tool' => 'x']);
    $mailer = new ArrayMailer();
    $integrations = new Integrations($app, Env::load($app));
    $integrations->useMailer($mailer);
    check(Reporter::sendDue($app->root, $integrations, $t0) === 1, 'one problem sent (assistant ones are off)');
    $m = $mailer->sent[0];
    check($m->to === ['dev@example.com'], 'to the developer');
    contains($m->subject, '1 new problem on the site');
    contains($m->text, 'Something went wrong and Lou could not finish a request.');
    check(!str_contains($m->text, $app->adminPath()) && !str_contains($m->text, 'admin.php') && !str_contains($m->text, '/home/acme'), 'no admin address, no folders');

    ProblemLog::resetNoted();
    $log->record('php-error', 'forms', 'RuntimeException: another');
    check(Reporter::sendDue($app->root, $integrations, $t0 + 600) === 0 && count($mailer->sent) === 1, 'not again within the hour');
    check(Reporter::sendDue($app->root, $integrations, $t0 + Reporter::EVERY) === 1 && count($mailer->sent) === 2, 'the next one after an hour');
    check(Reporter::sendDue($app->root, $integrations, $t0 + 3 * Reporter::EVERY) === 0, 'nothing new: no email');

    // a mail server that is down: noted once, tried again an hour later
    ProblemLog::resetNoted();
    $log->record('php-error', 'forms', 'RuntimeException: third');
    $mailer->fail = true;
    check(Reporter::sendDue($app->root, $integrations, $t0 + 5 * Reporter::EVERY) === 0, 'not sent');
    check(in_array('report-failed', array_column($log->groups(), 'code'), true), 'noted');
    check(Reporter::sendDue($app->root, $integrations, $t0 + 5 * Reporter::EVERY + 60) === 0 && count($mailer->sent) === 2, 'no retry right away');

    Fs::writeJson($app->varDir . '/settings.json', ['problems' => ['email' => '']] + Fs::readJson($app->varDir . '/settings.json'));
    $mailer->fail = false;
    check(Reporter::sendDue($app->root, $integrations, $t0 + 9 * Reporter::EVERY) === 0, 'off: nothing is sent');
});

test('problems: a GitHub report holds the problem, the Lou and PHP versions and nothing about the site', function () {
    [$log, $root] = problem_log();
    $log->record('php-error', 'admin', 'RuntimeException: boom', [], "#0 src/A.php:1 a()\n" . str_repeat("#1 src/B.php:2 b()\n", 400), 'src/A.php:9');
    $g = $log->groups()[0];
    $url = Reporter::issueUrl($g, 'Lou-CMS/Lou');
    check(str_starts_with($url, 'https://github.com/Lou-CMS/Lou/issues/new?title=') && strlen($url) <= 7000, 'a short enough link');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
    contains($q['title'], '[php-error] RuntimeException: boom');
    contains($q['body'], '**Lou:** ' . App::VERSION . ' · **PHP:** ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
    contains($q['body'], 'at src/A.php:9');
    check(!str_contains($q['body'], 'Példa Kft.') && !str_contains($q['body'], 'example.com'), 'no site name or address');
});

test('problems: a rate limit is one entry per assistant, whatever tools hit it, and old per-tool entries are folded', function () {
    [$log, $root] = problem_log(1_800_000_000);
    $msg = 'Rate limit reached (300 calls per 10 minutes). Wait a few minutes.';
    $log->record('mcp-rate-limit', 'mcp', $msg, ['tool' => 'read_site_file', 'who' => 'Claude (Ann)']);
    ProblemLog::resetNoted();   // each MCP call is its own PHP process
    $log->record('mcp-rate-limit', 'mcp', $msg, ['tool' => 'write_site_file', 'who' => 'Claude (Ann)']);
    ProblemLog::resetNoted();
    $log->record('mcp-rate-limit', 'mcp', $msg, ['tool' => 'read_site_file', 'who' => 'Claude (Ann)']);
    $log->record('mcp-rate-limit', 'mcp', $msg, ['tool' => 'list_pages', 'who' => 'Copilot (Bob)']);
    $groups = $log->groups();
    check(count($groups) === 2, 'one entry per assistant, not per tool (got ' . count($groups) . ')');
    $ann = array_values(array_filter($groups, fn ($g) => $g['vars']['who'] === 'Claude (Ann)'))[0];
    check($ann['count'] === 3, 'all three calls counted');
    check($ann['tools'] === ['write_site_file', 'read_site_file'], 'the tools that hit it, latest last: ' . json_encode($ann['tools']));

    // an install upgraded from 0.11 has one entry per tool: they are folded into one
    $file = "$root/var/logs/problems.json";
    $old = ['reported_at' => 0, 'groups' => []];
    foreach (['aaaa' => ['read_site_file', 1_799_999_000, true], 'bbbb' => ['write_site_file', 1_799_999_500, false]] as $id => [$tool, $last, $seen]) {
        $old['groups'][$id] = ['id' => $id, 'code' => 'mcp-rate-limit', 'kind' => 'assistant', 'source' => 'mcp', 'message' => $msg,
            'vars' => ['tool' => $tool, 'who' => 'Claude (Ann)'], 'detail' => '', 'where' => '', 'count' => 2, 'first' => $last - 100,
            'last' => $last, 'version' => '0.11.0', 'seen' => $seen, 'reported' => false];
    }
    Fs::writeJson($file, $old);
    $groups = $log->groups();
    check(count($groups) === 1, 'folded into one');
    check($groups[0]['count'] === 4 && $groups[0]['seen'] === false && $groups[0]['first'] === 1_799_999_000 - 100, 'counts added, still new, first kept');
    check($groups[0]['tools'] === ['read_site_file', 'write_site_file'], 'both tools listed');
    ProblemLog::resetNoted();
    $log->record('mcp-rate-limit', 'mcp', $msg, ['tool' => 'list_pages', 'who' => 'Claude (Ann)']);
    check(count($log->groups()) === 1 && $log->groups()[0]['count'] === 5, 'a new hit lands on the folded entry');
    check($log->delete($groups[0]['id']) && $log->groups() === [], 'the folded entry can be deleted');
});
