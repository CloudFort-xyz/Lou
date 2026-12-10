<?php

declare(strict_types=1);

namespace Lou\Plugin;

use Lou\App;
use Lou\Db\Database;
use Lou\Http\Request;
use Lou\Http\Response;

/**
 * What a plugin's admin page gets (Registry::adminRoute(), menuItem() counts, dashboard()): the request, the signed-in
 * user, translations and the admin's page layout. Login, role and CSRF checks have already run when a route is called.
 */
final class AdminContext
{
    /** @param array<string, \Closure> $fn the admin's helpers: user, role, tr, page, render, done, doneAt, time */
    public function __construct(
        public readonly Context $plugin,
        public readonly Request $req,
        public readonly Database $db,
        private readonly array $fn,
    ) {
    }

    /**
     * The same page, request and user, as another enabled plugin (null when it is off): for a plugin whose callback
     * runs on another plugin's page (Forms' forms.submission-view) and renders its own views.
     */
    public function asPlugin(string $id): ?self
    {
        $other = $this->plugin->other($id);
        return $other === null ? null : new self($other, $this->req, $this->db, $this->fn);
    }

    public function app(): App
    {
        return $this->plugin->app;
    }

    /** The signed-in user's name. */
    public function user(): ?string
    {
        return ($this->fn['user'])();
    }

    /** 'admin', 'editor' or 'contributor'. */
    public function role(): string
    {
        return ($this->fn['role'])();
    }

    /** Translated plain text in the admin's language (Lou's own strings and the plugin's lang/<lang>.php). @param array<string, mixed> $vars */
    public function tr(string $message, array $vars = []): string
    {
        return ($this->fn['tr'])($message, $vars);
    }

    /**
     * An admin page: the plugin's views/<view>.php inside the admin layout. Views get what Lou's own views get
     * ($t, $e, $csrf, $self, $time …) plus $vars.
     * @param array<string, mixed> $vars
     */
    public function page(string $title, string $view, array $vars = [], int $status = 200): Response
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]*$/', $view)) {
            throw new \InvalidArgumentException("Bad view name '$view'");
        }
        return ($this->fn['page'])($title, $this->plugin->plugin->dir . "/views/$view.php", $vars, $status);
    }

    /** A view of the plugin (views/<view>.php) as HTML, without the layout: for dashboard widgets. @param array<string, mixed> $vars */
    public function render(string $view, array $vars = []): string
    {
        if (!preg_match('/^[a-z0-9_][a-z0-9-]*$/', $view)) {
            throw new \InvalidArgumentException("Bad view name '$view'");
        }
        return ($this->fn['render'])($this->plugin->plugin->dir . "/views/$view.php", $vars);
    }

    /** Back to an admin route after a POST, with a one-time notice. */
    public function done(string $route, string $message): Response
    {
        return ($this->fn['done'])($route, $message);
    }

    /** Like done(), for a whole query string (r=submissions&form=contact). */
    public function doneAt(string $query, string $message): Response
    {
        return ($this->fn['doneAt'])($query, $message);
    }

    public function time(): int
    {
        return ($this->fn['time'])();
    }
}
