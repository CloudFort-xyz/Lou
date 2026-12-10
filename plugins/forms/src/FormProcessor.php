<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\App;
use Lou\Captcha\ProofOfWork;
use Lou\Captcha\Protection;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Http\Response;
use Lou\Integrations;
use Lou\LouException;
use Lou\Mail\Message;
use Lou\Problems\ProblemLog;
use Lou\Support\Fs;
use Lou\Support\Html;

/**
 * Handles every visitor-facing submission (submit.php in the endpoint folder): contact forms, newsletter sign-ups, anything
 * defined under 'forms' in site/config.php.
 *
 * Pipeline: method/size → form lookup → origin → honeypot → token/min time → rate limit → captcha (Captcha\Protection)
 *           → validation → actions (store first, then email / subscribe / webhook) → response.
 */
final class FormProcessor
{
    private const MAX_BODY = 65536;
    private const TOKEN_MAX_AGE = 7200;

    /**
     * @param array<string, Action>    $actions    actions other plugins add (forms.action), by name
     * @param array<string, FieldType> $fieldTypes field types other plugins add (forms.field), by name
     */
    public function __construct(
        private readonly App $app,
        private readonly Database $db,
        private readonly Integrations $integrations,
        private readonly ?int $now = null,
        private readonly array $actions = [],
        private readonly array $fieldTypes = [],
    ) {
    }

    /** The processor the endpoint and `php lou retry` use: with the enabled plugins' actions and field types. */
    public static function forContext(\Lou\Plugin\Context $ctx, ?int $now = null): self
    {
        return self::withExtensions($ctx->app, $ctx->db(), $ctx->integrations(), $ctx->extensions('forms.action'), $ctx->extensions('forms.field'), $now);
    }

    /**
     * A processor with what the enabled plugins add to forms (Registry::extend('forms.action' / 'forms.field')).
     * @param list<mixed> $actions @param list<mixed> $fields
     */
    public static function withExtensions(App $app, Database $db, Integrations $integrations, array $actions, array $fields, ?int $now = null): self
    {
        // each is constructed with the App (a class without a constructor, or one that takes nothing, ignores it)
        $pick = static function (array $list, string $interface) use ($app): array {
            $out = [];
            foreach ($list as $e) {
                if (is_array($e) && is_string($e['name'] ?? null) && is_string($e['class'] ?? null) && is_subclass_of($e['class'], $interface)) {
                    $out[$e['name']] = new $e['class']($app);
                }
            }
            return $out;
        };
        return new self($app, $db, $integrations, $now, $pick($actions, Action::class), $pick($fields, FieldType::class));
    }

    public function handle(Request $req): Response
    {
        if ($req->method === 'GET' && isset($req->query['token'])) {
            return $this->issueToken((string) $req->query['token']);
        }
        if ($req->method !== 'POST') {
            return new Response(405, '', ['Allow' => 'POST']);
        }
        $formId = $req->input('form');
        $def = $this->app->config['forms'][$formId] ?? null;
        // too big for this form, or bigger than PHP's post_max_size (then PHP dropped the whole post, even the form id)
        if ($req->contentLength > self::MAX_BODY + (is_array($def) ? $this->extraBytes($def) : 0)) {
            $lang = in_array($req->input('lang'), $this->app->config['languages'], true) ? $req->input('lang') : $this->app->config['default_language'];
            $t = new Strings($this->app, $lang);
            return $req->wantsJson()
                ? Response::json(413, ['ok' => false, 'message' => $t->get('form.error.too_large'), 'errors' => (object) []])
                : Response::html(413, $this->messagePage($t, $t->get('form.error.too_large'), [], $req->header('referer')));
        }
        $lang = in_array($req->input('lang'), $this->app->config['languages'], true)
            ? $req->input('lang') : $this->app->config['default_language'];
        $t = new Strings($this->app, $lang);
        if (!is_array($def)) {
            return Response::json(404, ['ok' => false, 'message' => 'Unknown form']);
        }

        if (!$this->originAllowed($req)) {
            return Response::json(403, ['ok' => false, 'message' => 'Cross-origin submission rejected']);
        }

        // honeypot: bots get a fake success and nothing is stored or sent
        if ($req->input('website') !== '') {
            return $this->success($req, $def, $t);
        }

        // signed min-time token (set by forms.js; optional unless the form requires it)
        $token = $req->input('_token');
        if ($token !== '' || !empty($def['require_token'])) {
            $age = (new Token($this->integrations->env->appKey()))->age($token, $formId, $this->time());
            $min = (int) ($def['min_seconds'] ?? 3);
            if ($age === null || $age < $min || $age > self::TOKEN_MAX_AGE) {
                return $this->success($req, $def, $t); // looks like a bot: fake success
            }
        }

        if (!$this->rateLimit($req, $formId)) {
            return $this->failure($req, 429, $t->get('form.error.rate'), [], $t);
        }

        $type = (new Protection($this->app))->formCaptcha($formId);
        if ($type !== null) {
            $captcha = $this->integrations->captcha($type, "form:$formId", $this->db, $this->now);
            if (!$captcha->verify($req->input($captcha->field()), $req->ip)) {
                return $this->failure($req, 422, $t->get('form.error.captcha'), [], $t);
            }
        }

        [$data, $errors, $special] = $this->validate((array) ($def['fields'] ?? []), $req);
        if ($errors) {
            $messages = [];
            foreach ($errors as $field => [$key, $params]) {
                $label = $t->has("form.$field") ? $t->get("form.$field") : ucfirst($field);
                $messages[$field] = $t->get($key, $params + ['field' => $label]);
            }
            return $this->failure($req, 422, $t->get('form.error'), $messages, $t);
        }

        try {
            $this->process($formId, $lang, $def, $data, $req, $special);
        } catch (\Throwable $e) {
            ProblemLog::for($this->app)->record('form-failed', 'forms', get_class($e) . ': ' . $e->getMessage(), ['form' => $formId],
                ProblemLog::trace($e, $this->app->root), ProblemLog::relative($e->getFile(), $this->app->root) . ':' . $e->getLine());
            return $this->failure($req, 500, $t->get('form.error.server'), [], $t);
        }
        return $this->success($req, $def, $t);
    }

    /**
     * Store the submission, then run the remaining actions. Failures after storing are recorded
     * (status "partial") and can be retried with `php lou retry`.
     */
    /**
     * Text fields go through Validator; a field whose rules start with a plugin's field type goes to that type.
     * @return array{0: array<string, string>, 1: array<string, array{0: string, 1: array}>, 2: array<string, mixed>} [data, errors, field type values]
     */
    private function validate(array $fields, Request $req): array
    {
        $text = [];
        $special = [];
        $errors = [];
        foreach ($fields as $field => $rules) {
            $list = array_values(array_filter(explode('|', (string) $rules)));
            if (isset($list[0], $this->fieldTypes[$list[0]])) {
                [$value, $error] = $this->fieldTypes[$list[0]]->validate((string) $field, array_slice($list, 1), $req);
                $special[(string) $field] = $value;
                if ($error !== null) {
                    $errors[(string) $field] = $error;
                }
            } else {
                $text[$field] = $rules;
            }
        }
        [$data, $textErrors] = Validator::validate($text, $req->post);
        return [$data + array_fill_keys(array_keys($special), ''), $textErrors + $errors, $special];
    }

    /** What plugin field types let this form's posts add to the body size limit. */
    private function extraBytes(array $def): int
    {
        $extra = 0;
        foreach ((array) ($def['fields'] ?? []) as $rules) {
            $list = array_values(array_filter(explode('|', (string) $rules)));
            if (isset($list[0], $this->fieldTypes[$list[0]])) {
                $extra += max(0, $this->fieldTypes[$list[0]]->maxBytes(array_slice($list, 1)));
            }
        }
        return $extra;
    }

    /** @param array<string, mixed> $special values of plugin field types, kept by their store() once the id exists */
    public function process(string $formId, string $lang, array $def, array $data, ?Request $req = null, array $special = []): int
    {
        $this->db->run(
            'INSERT INTO submissions (form, lang, data, status, results, ip_hash, user_agent, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$formId, $lang, json_encode($data, JSON_UNESCAPED_UNICODE), 'pending', '[]',
             $req ? $this->ipHash($req->ip) : null, $req ? mb_substr($req->header('user-agent'), 0, 300) : null, gmdate('c', $this->time())],
        );
        $id = (int) $this->db->pdo->lastInsertId();
        if ($special) {
            $run = new FormRun($this->app, $this->db, $this->integrations, $id, $formId, $lang, $data, $this->time());
            $fields = (array) ($def['fields'] ?? []);
            foreach ($special as $field => $value) {
                $type = explode('|', (string) $fields[$field])[0];
                $data[$field] = $this->fieldTypes[$type]->store($run, $field, $value);
            }
            $this->db->run('UPDATE submissions SET data = ? WHERE id = ?', [json_encode($data, JSON_UNESCAPED_UNICODE), $id]);
        }
        $this->runActions($id, $formId, $lang, $def, $data, []);
        return $id;
    }

    /** Re-run failed actions of partial submissions. @return array{retried: int, fixed: int} */
    public function retry(): array
    {
        $rows = $this->db->run("SELECT * FROM submissions WHERE status = 'partial' ORDER BY id")->fetchAll();
        $fixed = 0;
        foreach ($rows as $row) {
            $def = $this->app->config['forms'][$row['form']] ?? null;
            if (!is_array($def)) {
                continue;
            }
            $prev = json_decode($row['results'], true) ?: [];
            $status = $this->runActions((int) $row['id'], $row['form'], $row['lang'], $def, json_decode($row['data'], true) ?: [], $prev);
            $fixed += $status === 'ok' ? 1 : 0;
        }
        return ['retried' => count($rows), 'fixed' => $fixed];
    }

    /**
     * @param array<int, array{action: string, ok: bool, error?: string}> $previous results of an earlier run
     */
    private function runActions(int $id, string $formId, string $lang, array $def, array $data, array $previous): string
    {
        $results = [];
        foreach (array_values((array) ($def['actions'] ?? [])) as $i => $action) {
            $type = (string) ($action[0] ?? $action['type'] ?? '');
            if ($type === 'store') {
                continue; // always stored above
            }
            if (($previous[$i]['ok'] ?? false) === true) {
                $results[$i] = $previous[$i]; // already done, don't send twice
                continue;
            }
            try {
                match (true) {
                    $type === 'email'   => $this->actionEmail($formId, $lang, $action, $data),
                    $type === 'webhook' => $this->integrations->webhook((string) ($action['webhook'] ?? ''))
                        ->post(['event' => 'submission', 'form' => $formId, 'lang' => $lang, 'id' => $id, 'data' => $data]),
                    isset($this->actions[$type]) => $this->actions[$type]->run(
                        new FormRun($this->app, $this->db, $this->integrations, $id, $formId, $lang, $data, $this->time()), (array) $action),
                    $type === 'subscribe' => throw new LouException("The action 'subscribe' needs the Newsletter plugin (Settings → Plugins)"),
                    default => throw new LouException("Unknown action '$type'"),
                };
                $results[$i] = ['action' => $type, 'ok' => true];
            } catch (\Throwable $e) {
                $results[$i] = ['action' => $type, 'ok' => false, 'error' => mb_substr($e->getMessage(), 0, 500)];
                ProblemLog::for($this->app)->record('form-action-failed', 'forms', $e->getMessage(), ['form' => $formId, 'action' => (string) $type]);
            }
        }
        $failed = array_filter($results, fn ($r) => !$r['ok']);
        $status = $failed ? 'partial' : 'ok';
        $this->db->run('UPDATE submissions SET status = ?, results = ? WHERE id = ?',
            [$status, json_encode($results, JSON_UNESCAPED_UNICODE), $id]);
        return $status;
    }

    private function actionEmail(string $formId, string $lang, array $action, array $data): void
    {
        $to = (array) ($action['to'] ?? throw new LouException("Email action of '$formId' needs 'to'"));
        // 'to_by' => ['field' => 'topic', 'map' => ['job' => 'hr@…']]: a field's value picks the recipients;
        // values not in the map (or an empty field) fall back to 'to'.
        if (isset($action['to_by']['field'], $action['to_by']['map'])) {
            $value = (string) ($data[(string) $action['to_by']['field']] ?? '');
            if ($value !== '' && isset($action['to_by']['map'][$value])) {
                $to = (array) $action['to_by']['map'][$value];
            }
        }
        $replace = $data + ['form' => $formId, 'site' => $this->app->config['name']];
        $subject = (string) ($action['subject'] ?? '[{site}] New {form} submission');
        foreach ($replace as $k => $v) {
            $subject = str_replace('{' . $k . '}', (string) $v, $subject);
        }
        $subject = mb_substr(str_replace(["\r", "\n"], ' ', $subject), 0, 200);

        $lines = [];
        foreach ($data as $k => $v) {
            if ($v === '') {
                continue;
            }
            $lines[] = str_contains($v, "\n") ? "$k:\n$v\n" : "$k: $v";
        }
        $text = implode("\n", $lines) . "\n\n--\nForm: $formId ($lang) · " . gmdate('Y-m-d H:i') . " UTC\n";

        $replyField = (string) ($action['reply_to'] ?? 'email');
        $replyTo = isset($data[$replyField]) && filter_var($data[$replyField], FILTER_VALIDATE_EMAIL) ? $data[$replyField] : null;

        $this->integrations->mailer()->send(new Message($to, $subject, $text, $replyTo, $data['name'] ?? null));
    }

    // ---------------------------------------------------------------- checks

    private function issueToken(string $formId): Response
    {
        if (!isset($this->app->config['forms'][$formId])) {
            return Response::json(404, ['ok' => false]);
        }
        $out = ['token' => (new Token($this->integrations->env->appKey()))->create($formId, $this->time())];
        if ((new Protection($this->app))->formCaptcha($formId) === 'builtin') {
            // the built-in spam check's puzzle comes with the token; forms.js solves it while the visitor types
            $captcha = $this->integrations->captcha('builtin', "form:$formId", null, $this->now);
            $out['challenge'] = $captcha instanceof ProofOfWork ? $captcha->challenge() : null;
        }
        return Response::json(200, $out);
    }

    /** Same-origin check via Origin (or Referer). Requests without either are allowed (old browsers, no-JS posts). */
    private function originAllowed(Request $req): bool
    {
        $source = $req->header('origin') ?: $req->header('referer');
        if ($source === '' || $source === 'null') {
            return $source === '';
        }
        $host = strtolower((string) parse_url($source, PHP_URL_HOST));
        $allowed = array_map('strtolower', array_filter([
            $req->header('host') ? explode(':', $req->header('host'))[0] : null,
            parse_url((string) $this->app->config['base_url'], PHP_URL_HOST),
            ...(array) ($this->app->config['allowed_origins'] ?? []),
        ]));
        return in_array($host, $allowed, true);
    }

    private function rateLimit(Request $req, string $formId): bool
    {
        ['max' => $max, 'window' => $window] = (new Protection($this->app))->formRateLimit($formId);
        $now = $this->time();
        $key = $this->ipHash($req->ip) . '|' . $formId;

        if (random_int(1, 50) === 1) {
            $this->db->run('DELETE FROM rate_limits WHERE ts < ?', [$now - 86400]);
        }
        $count = (int) $this->db->run('SELECT COUNT(*) FROM rate_limits WHERE key = ? AND ts > ?', [$key, $now - $window])->fetchColumn();
        if ($count >= $max) {
            return false;
        }
        $this->db->run('INSERT INTO rate_limits (key, ts) VALUES (?, ?)', [$key, $now]);
        return true;
    }

    /** Visitor IPs are never stored in clear text. */
    private function ipHash(string $ip): string
    {
        return substr(hash_hmac('sha256', $ip, $this->integrations->env->appKey()), 0, 32);
    }

    // ---------------------------------------------------------------- responses

    private function success(Request $req, array $def, Strings $t): Response
    {
        if ($req->wantsJson()) {
            return Response::json(200, ['ok' => true, 'message' => $t->get((string) ($def['success_message'] ?? 'form.success'))]);
        }
        $page = $def['success']['page'] ?? null;
        if (is_string($page) && ($url = $this->pageUrl($page, $t->lang)) !== null) {
            return Response::redirect($url);
        }
        return Response::html(200, $this->messagePage($t, $t->get('form.success'), []));
    }

    /** @param array<string, string> $fieldErrors */
    private function failure(Request $req, int $status, string $message, array $fieldErrors, Strings $t): Response
    {
        if ($req->wantsJson()) {
            return Response::json($status, ['ok' => false, 'message' => $message, 'errors' => (object) $fieldErrors]);
        }
        return Response::html($status, $this->messagePage($t, $message, $fieldErrors, $req->header('referer')));
    }

    /** Minimal page for visitors without JavaScript. */
    private function messagePage(Strings $t, string $message, array $errors, string $back = ''): string
    {
        $items = '';
        foreach ($errors as $e) {
            $items .= '<li>' . Html::escape($e) . '</li>';
        }
        $backLink = $back !== '' && $this->originAllowed(new Request('GET', headers: ['referer' => $back]))
            ? '<p><a href="' . Html::escape($back) . '">' . Html::escape($t->get('form.back')) . '</a></p>' : '';
        return '<!doctype html><html lang="' . Html::escape($t->lang) . '"><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . Html::escape($message) . '</title>'
            . '<link rel="stylesheet" href="' . Html::escape($this->app->endpoint('message.css') . '?v=' . App::VERSION) . '">'
            . '<body>'
            . '<p>' . Html::escape($message) . '</p>' . ($items ? "<ul>$items</ul>" : '') . $backLink . '</body></html>';
    }

    private function pageUrl(string $pageId, string $lang): ?string
    {
        $file = $this->app->varDir . '/manifest.json';
        $manifest = is_file($file) ? Fs::readJson($file) : [];
        return $manifest["$pageId|$lang"] ?? null;
    }

    private function time(): int
    {
        return $this->now ?? time();
    }
}
