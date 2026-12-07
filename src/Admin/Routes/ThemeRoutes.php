<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\Previews;
use Lou\Build\CustomCode;
use Lou\Build\CustomCss;
use Lou\Content\Site;
use Lou\Content\Workspace;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Setup\Deployer;
use Lou\Setup\DesignImport;
use Lou\Setup\ThemeLibrary;
use Lou\Support\Fs;
use Lou\Support\Str;

/**
 * Theme: design uploads, the theme library, custom head/body code and custom CSS.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait ThemeRoutes
{
    /**
     * Custom code: HTML that live builds put before </head> and </body> on every page (analytics, tag managers),
     * with the extra Content-Security-Policy sources it needs. Kept in site/code.json, so it goes through the draft,
     * Review and History like every other change. Admins only: it runs for every visitor.
     */
    private function rGetCode(array $extra = []): Response
    {
        $d = $this->draft();
        $d->rebase();
        $siteDir = $d->app()->siteDir;
        $problems = [];
        try {
            $code = CustomCode::load($siteDir);
        } catch (LouException $e) {
            $code = new CustomCode();
            $problems[] = $e->getMessage();
        }
        $code = $extra['code'] ?? $code;
        $stub = (string) file_get_contents($this->app->stubsDir . '/.htaccess');
        $policy = preg_match('/Content-Security-Policy\s+"([^"]*)"/i', $stub, $m) ? $m[1] : '';
        return $this->page($this->tr('Custom code'), 'code', [
            'code'     => $code,
            'problems' => array_merge($problems, $extra['problems'] ?? []),
            'blocked'  => array_map(fn (string $n): string => $this->tr($n), $code->blocked()),
            'found'    => (new CustomCode($code->head, $code->body))->sources(),
            'policy'   => $policy !== '' ? CustomCode::extendPolicy($policy, $code->sources()) : '',
            'live'     => $this->liveCode(),
            'cspMode'  => CustomCode::validMode($this->app->config['csp'] ?? null),
        ], $extra ? 422 : 200);
    }

    /** Whether the live site has custom code (a broken file counts as none: the build would have failed). */
    private function liveCode(): bool
    {
        try {
            return !CustomCode::load($this->app->siteDir)->isEmpty();
        } catch (LouException) {
            return false;
        }
    }

    private function rPostCode(): Response
    {
        $csp = array_map('strval', array_filter((array) ($this->req->post['csp'] ?? []), 'is_string'));
        try {
            $code = CustomCode::fromInput($this->req->input('head'), $this->req->input('body'), $csp);
        } catch (LouException $e) {
            // keep what was typed, so a typo in one address doesn't lose the pasted snippets
            return $this->rGetCode(['problems' => [$this->trError($e)],
                'code' => new CustomCode($this->req->input('head'), $this->req->input('body'))]);
        }
        $d = $this->draft();
        $d->open();
        $file = $d->siteDir() . '/' . CustomCode::FILE;
        $before = is_file($file) ? (string) file_get_contents($file) : null;
        $changed = $before === null ? !$code->isEmpty() : $before !== $code->json();
        if ($changed) {
            Fs::write($file, $code->json());
            $d->touch();
        }
        if (!$d->hasChanges()) {
            $d->discard();
        }
        $this->db->audit('admin', 'code', $changed ? sprintf('head %d bytes, body %d bytes, %d extra CSP sources', strlen($code->head), strlen($code->body),
            array_sum(array_map('count', $code->csp))) : 'unchanged', $this->user());
        $this->session->set('flash', $changed
            ? $this->tr('Saved to your draft. The code goes live when the change is published on the Review page.')
            : $this->tr('Nothing changed.'));
        return Response::redirect($this->self() . '?r=code');
    }

    /**
     * Theme → Custom CSS: site-wide CSS in site/custom.css, linked after the theme's stylesheets on every page, previews
     * and the editor included. Not part of the theme, so switching themes keeps it. It goes through the draft, Review
     * and History like every other change. Admins in the admin; assistants may change it too (unlike custom code):
     * a stylesheet can't run code, and design work is what assistants are for.
     */
    private function rGetCustomCss(array $extra = []): Response
    {
        $d = $this->draft();
        $d->rebase();
        $css = $extra['css'] ?? CustomCss::read($d->app()->siteDir);
        $live = CustomCss::read($this->app->siteDir);
        return $this->page($this->tr('Custom CSS'), 'custom-css', [
            'css'      => $css,
            'problems' => $extra['problems'] ?? [],
            'warnings' => isset($extra['problems']) ? [] : CustomCss::warnings($css, fn (string $s, array $v): string => $this->tr($s, $v)),
            'live'     => $live !== '',
            'drafted'  => in_array(CustomCss::FILE, $d->changedFiles(), true),
            'staged'   => in_array(CustomCss::FILE, Workspace::staging($this->app)->changedFiles(), true),
            'lines'    => $css === '' ? 0 : substr_count(rtrim($css), "\n") + 1,
        ], isset($extra['problems']) ? 422 : 200);
    }

    private function rPostCustomCss(): Response
    {
        $css = CustomCss::clean($this->req->input('css'));
        if ($problems = CustomCss::check($css)) {
            // keep what was typed, so nothing is lost
            return $this->rGetCustomCss(['problems' => array_map(fn (string $p): string => $this->tr($p), $problems), 'css' => $css]);
        }
        $d = $this->draft();
        $d->open();
        $file = $d->siteDir() . '/' . CustomCss::FILE;
        $before = CustomCss::read($d->siteDir());
        $changed = $before !== $css;
        if ($changed) {
            $css === '' ? @unlink($file) : Fs::write($file, $css);
            $d->touch();
        }
        if (!$d->hasChanges()) {
            $d->discard();
        }
        $this->db->audit('admin', 'custom-css', $changed ? sprintf('%d bytes', strlen($css)) : 'unchanged', $this->user());
        $this->session->set('flash', match (true) {
            !$changed     => $this->tr('Nothing changed.'),
            $css === ''   => $this->tr('The custom CSS is removed in your draft. It is gone from the site once the change is published on the Review page.'),
            default       => $this->tr('Saved to your draft. Check it in the preview, then publish it on the Review page.'),
        });
        return Response::redirect($this->self() . '?r=custom-css');
    }

    /**
     * The site's theme (templates, styles, scripts, design images): what was last uploaded, whether an upload
     * is still waiting for review, and the upload form. Updating Lou itself stays on the Updates page.
     */
    private function rGetTheme(array $extra = []): Response
    {
        $last = $this->db->run("SELECT at, actor, detail FROM audit_log WHERE action = 'design-upload' ORDER BY id DESC LIMIT 1")->fetch() ?: null;
        if ($last) {
            $last['name'] = preg_match('/^(.*): \d+ written,/s', (string) $last['detail'], $m) ? $m[1] : '';
        }
        $files = array_keys(Deployer::designHashes($this->app->siteDir));
        // theme files among changed files (staging, the admin's draft); editor photos are content, not theme
        $design = static fn (array $changed): int => count(array_filter($changed, static fn (string $p): bool =>
            (bool) preg_match('#^(templates|assets)/#', $p) && !str_starts_with($p, 'assets/uploads/')));
        $count = static fn (callable $f): int => count(array_filter($files, $f));
        $library = new ThemeLibrary($this->app);
        return $this->page($this->tr('Theme'), 'theme', $extra + [
            'themes'    => $library->all(),
            'activeId'  => $library->activeId(),
            'previewError' => null,
            'last'      => $last,
            'themeStaged'  => $design(Workspace::staging($this->app)->changedFiles()),
            'themeDrafted' => $design($this->draft()->changedFiles()),
            'baseline'  => is_file($this->app->varDir . '/deploy-design.json'),
            'templates' => $count(static fn (string $p): bool => str_starts_with($p, 'templates/')),
            'code'      => $count(static fn (string $p): bool => str_starts_with($p, 'assets/') && (bool) preg_match('/\.(css|js|mjs)$/i', $p)),
            'images'    => $count(static fn (string $p): bool => str_starts_with($p, 'assets/') && !preg_match('/\.(css|js|mjs)$/i', $p)),
            'maxUpload' => (string) ini_get('upload_max_filesize'),
        ]);
    }

    /**
     * A client site zip: its design is kept in the theme library, and its templates and assets go into the
     * uploader's draft (with the deploy rule: files changed on the server are kept), then through Review.
     */
    private function rPostDesignUpload(): Response
    {
        $file = $this->req->files['site'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !$this->isUploaded((string) $file['tmp_name'])) {
            throw new LouException($this->tr('Upload a site .zip'));
        }
        $name = mb_substr(basename(str_replace('\\', '/', (string) ($file['name'] ?? ''))), 0, 100) ?: 'a zip';
        $library = new ThemeLibrary($this->app);
        // the theme in use is kept too, so the library always has something to switch back to
        $library->keepActive($this->tr('Earlier theme (saved automatically)'), $this->user());
        $id = $library->addZip((string) $file['tmp_name'], $name, $this->user());
        return $this->importDesign($library->siteDir($id), $name, false, 'design-upload', $this->req->input('review') === '1');
    }

    /** Switch to a stored theme: the design becomes exactly the theme's, in the draft, then through Review. */
    private function rPostThemeActivate(): Response
    {
        $library = new ThemeLibrary($this->app);
        $theme = $library->get($this->req->input('id'));
        $library->keepActive($this->tr('Earlier theme (saved automatically)'), $this->user());
        return $this->importDesign($library->siteDir($theme['id']), (string) $theme['name'], true, 'theme-activate', true);
    }

    /**
     * Download a theme as a zip that Admin → Theme accepts back (ThemeLibrary::writeZip): a stored theme, or with
     * id "current" the design in use, including changes made on the server since the last upload.
     */
    private function rPostThemeDownload(): Response
    {
        $library = new ThemeLibrary($this->app);
        $id = $this->req->input('id');
        if ($id === 'current') {
            $theme = null;
            $name = 'theme-' . Str::slug((string) ($this->app->config['name'] ?? ''), 'site') . '-' . gmdate('Ymd') . '.zip';
        } else {
            $theme = $library->get($id);
            $name = 'theme-' . Str::slug((string) preg_replace('/\.zip$/i', '', (string) $theme['name']), 'theme') . '.zip';
        }
        $tmp = $this->app->varDir . '/.theme-zip-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $library->writeZip($theme['id'] ?? null, $tmp);
            $data = (string) file_get_contents($tmp);
        } finally {
            @unlink($tmp);
        }
        $this->db->audit('admin', 'theme-download', $theme === null ? 'current' : (string) $theme['name'], $this->user());
        return new Response(200, $data, [
            'Content-Type' => 'application/zip', 'Content-Disposition' => "attachment; filename=\"$name\"",
        ]);
    }

    /** Build (or rebuild) the preview of a stored theme on today's live content, then open it. */
    private function rPostThemePreview(): Response
    {
        $theme = (new ThemeLibrary($this->app))->get($this->req->input('id'));
        try {
            $p = (new Previews($this->app))->stable('theme', 'theme:' . $theme['id'], $this->user());
        } catch (LouException $e) {
            return $this->rGetTheme(['previewError' => ['id' => $theme['id'], 'message' => $this->tr('Site content is invalid:'), 'errors' => $e->errors ?: [$e->getMessage()]]]);
        }
        // the button opens a new tab: it lands on the fresh preview itself
        return Response::redirect(Previews::urlPrefix($this->app, $p['token']) . '/');
    }

    private function rPostThemeDelete(): Response
    {
        $library = new ThemeLibrary($this->app);
        $theme = $library->get($this->req->input('id'));
        if ($library->activeId() === $theme['id']) {
            throw new LouException($this->tr('The theme in use cannot be deleted.'));
        }
        (new Previews($this->app))->revokeSource('theme:' . $theme['id']);
        $library->delete($theme['id']);
        $this->db->audit('admin', 'theme-delete', (string) $theme['name'], $this->user());
        return $this->done('theme', $this->tr('Deleted the theme {name}.', ['name' => $theme['name']]));
    }

    /**
     * Put a design into the admin's draft and, when asked and the draft held nothing else, straight on to staging
     * so the reviewer gets a ready preview. Otherwise it waits in the draft, and the result page says why.
     */
    private function importDesign(string $from, string $name, bool $replace, string $action, bool $review): Response
    {
        $draft = $this->draft();
        $draft->rebase();
        $hadDraft = $draft->hasChanges();
        $r = (new DesignImport($this->app))->fromDir($from, $draft, $replace);
        $this->db->audit('admin', $action, "$name: " . count($r['written']) . ' written, ' . count($r['deleted']) . ' deleted, '
            . count($r['skipped']) . ' skipped, ' . count($r['rejected']) . ' rejected', $this->user());
        $r += ['name' => $name, 'submitted' => false, 'held' => null, 'ready' => false, 'switched' => $replace];
        if (!$r['written'] && !$r['deleted']) {
            return $this->page($this->tr('Theme'), 'design-import', $r);
        }
        $r['held'] = match (true) {
            !$review                   => null,
            $hadDraft                  => 'draft',
            (bool) $draft->conflicts() => 'conflicts',
            default                    => false,
        };
        if ($r['held'] === false) {
            try {
                $summary = $replace ? $this->tr('Switch to the theme {name}', ['name' => $name]) : $this->tr('Site design from {name}', ['name' => $name]);
                $this->submitDraft($draft, $summary, false, $ready);
                $r['submitted'] = true;
                $r['ready'] = (bool) $ready;
            } catch (LouException $e) {
                $r['held'] = 'problems';
                $r['problems'] = [$this->trError($e)];
            }
        }
        if (!$r['submitted']) {
            (new Previews($this->app))->rebuild('draft:' . $this->owner());
        } elseif (!$r['skipped'] && !$r['rejected'] && !$r['replaced']) {
            $vars = ['name' => $name, 'changes' => $this->tr('{n} change|{n} changes', ['n' => count($r['written']) + count($r['deleted'])])];
            return $this->done('review', ($replace ? $this->tr('The switch to the theme {name} is on staging ({changes}).', $vars)
                    : $this->tr('The new design from {name} is on staging ({changes}).', $vars))
                . ($r['ready'] ? ' ' . $this->tr('Check the preview, then publish.') : ''));
        }
        return $this->page($this->tr('Theme'), 'design-import', $r);
    }
}
