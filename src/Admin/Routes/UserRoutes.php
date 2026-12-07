<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\Users;
use Lou\Http\Response;
use Lou\LouException;

/**
 * Users (administrators): invites, roles, sign-in links, two-step resets and removal.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait UserRoutes
{
    private function rGetUsers(): Response
    {
        return $this->page($this->tr('Users'), 'users', [
            'users'   => $this->users()->all(),
            'me'      => (string) $this->user(),
            'newLink' => $this->takeNewLink(),
            'roles'   => Users::ROLES,
            'now'     => $this->time(),
            'require2fa' => !empty($this->app->settings()['require_2fa']),
            'assistantCount' => count($this->tokens()->all()) + count($this->oauth()->grants()),
        ]);
    }

    /** For a lost phone: turn off someone's two-step login and sign them out. They set it up again after logging in. */
    private function rPostUser2faReset(): Response
    {
        $name = strtolower($this->req->input('name'));
        $this->users()->disableTotp($name);
        $this->users()->bumpSessions($name);
        if ($name === $this->user()) {
            $this->session->set('sv', $this->users()->sessionVersion($name));
        }
        $this->db->audit('admin', 'user-2fa-reset', $name, $this->user());
        return $this->done('user&name=' . rawurlencode($name), $this->tr('Two-step login was turned off for {name}. They can set it up again on their Profile page.', ['name' => $name]));
    }

    /** Invite someone: they get an email with a link to choose their own password. Nobody else ever knows it. */
    private function rPostUserInvite(): Response
    {
        $name = strtolower(trim($this->req->input('name')));
        $email = trim($this->req->input('email'));
        $role = $this->req->input('role');
        $token = $this->users()->invite($name, $email, $role, (string) $this->user(), $this->time());
        $sent = $this->sendLinkEmail($name, $email, 'invite', $token, Users::INVITE_TTL);
        $this->db->audit('admin', 'user-invite', "$name ($role)" . ($sent ? ', emailed' : ', email failed'), $this->user());
        $this->keepNewLink($name, $token, 'invite', $sent ? $email : null);
        return Response::redirect($this->self() . '?r=users');
    }

    private function rGetUser(): Response
    {
        $name = strtolower((string) ($this->req->query['name'] ?? ''));
        $record = $this->users()->get($name) ?? throw new LouException($this->tr('No such user.'));
        return $this->page($this->tr('Edit user: {name}', ['name' => $name]), 'user', [
            'name'     => $name,
            'record'   => $record,
            'me'       => (string) $this->user(),
            'roles'    => Users::ROLES,
            'lastAdmin' => $record['role'] === 'admin' && $this->users()->adminCount() <= 1,
            'recoveryLeft' => $this->users()->recoveryLeft($name),
            'newLink'  => $this->takeNewLink(),
            'activity' => $this->db->run("SELECT at, source, action, detail FROM audit_log WHERE actor = ? ORDER BY id DESC LIMIT 25", [$name])->fetchAll(),
            'now'      => $this->time(),
        ]);
    }

    /** Change a user's role and email address. Nobody changes their own role, so an admin can't lock themselves out. */
    private function rPostUserUpdate(): Response
    {
        $name = strtolower($this->req->input('name'));
        $users = $this->users();
        $record = $users->get($name) ?? throw new LouException($this->tr('No such user.'));
        $role = $this->req->input('role');
        $changes = [];
        if ($role !== '' && $role !== $record['role']) {
            if ($name === $this->user()) {
                throw new LouException($this->tr('You can’t change your own role. Ask another administrator.'));
            }
            $users->setRole($name, $role);
            $changes[] = "role {$record['role']} → $role";
        }
        $email = trim($this->req->input('email'));
        if ($email !== (string) ($record['email'] ?? '')) {
            $users->setEmail($name, $email);
            $changes[] = 'email ' . ($email !== '' ? 'changed' : 'removed');
        }
        if ($changes) {
            $this->db->audit('admin', 'user-update', "$name: " . implode(', ', $changes), $this->user());
        }
        return $this->done('user&name=' . rawurlencode($name), $changes ? $this->tr('The changes were saved. They apply right away, even if {name} is signed in.', ['name' => $name])
            : $this->tr('Nothing changed.'));
    }

    /** A new invite or password link for a user (emailed if they have an address, and shown once to the admin). */
    private function rPostUserLink(): Response
    {
        $name = strtolower($this->req->input('name'));
        $users = $this->users();
        $record = $users->get($name) ?? throw new LouException($this->tr('No such user.'));
        $purpose = $record['hash'] === '' ? 'invite' : 'reset';
        $token = $users->link($name, $purpose, (string) $this->user(), $this->time(), Users::INVITE_TTL);
        $email = (string) ($record['email'] ?? '');
        $sent = $email !== '' && $this->sendLinkEmail($name, $email, $purpose, $token, Users::INVITE_TTL);
        $this->db->audit('admin', "user-$purpose-link", $name . ($email === '' ? '' : ($sent ? ', emailed' : ', email failed')), $this->user());
        $this->keepNewLink($name, $token, $purpose, $sent ? $email : null);
        return Response::redirect($this->self() . '?r=user&name=' . rawurlencode($name));
    }

    /** End every session of a user (for yourself: every other one). */
    private function rPostUserSignout(): Response
    {
        $name = strtolower($this->req->input('name'));
        $me = (string) $this->user();
        $sv = $this->users()->bumpSessions($name);
        if ($name === $me) {
            $this->session->set('sv', $sv);
        }
        $this->db->audit('admin', 'user-signout', $name, $me);
        return $this->done('user&name=' . rawurlencode($name), $name === $me
            ? $this->tr('You were signed out everywhere else. This browser stays signed in.')
            : $this->tr('{name} was signed out everywhere.', ['name' => $name]));
    }

    private function rPostUserRemove(): Response
    {
        $name = strtolower($this->req->input('name'));
        if ($name === $this->user()) {
            throw new LouException($this->tr('You can’t remove yourself. Ask another administrator.'));
        }
        $this->users()->remove($name);
        $this->db->audit('admin', 'user-remove', $name, $this->user());
        return $this->done('users', $this->tr('{name} was removed and signed out.', ['name' => $name]));
    }

    /** Remember a fresh invite or reset link for the next page view only (like a new assistant token). */
    private function keepNewLink(string $name, string $token, string $purpose, ?string $emailedTo): void
    {
        $this->session->set('new_link', ['name' => $name, 'url' => (string) $this->linkUrl($token), 'purpose' => $purpose, 'emailed' => $emailedTo]);
    }

    /** @return array{name: string, url: string, purpose: string, emailed: ?string}|null */
    private function takeNewLink(): ?array
    {
        $link = $this->session->get('new_link');
        $this->session->set('new_link', null);
        return is_array($link) ? $link : null;
    }
}
