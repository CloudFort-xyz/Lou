<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\Users;
use Lou\Bridge\McpSwitch;
use Lou\Bridge\OAuth;
use Lou\Bridge\OAuthError;
use Lou\Bridge\OAuthServer;
use Lou\Http\Response;
use Lou\LouException;
use Lou\Settings;

/**
 * AI assistants: bridge tokens, OAuth sign-in and consent, and the MCP switch.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait AssistantRoutes
{
    private function rGetAssistants(): Response
    {
        // shown once: taken out of the session on the first page view after creating it
        $new = $this->session->get('new_token');
        if ($new !== null) {
            $this->session->set('new_token', null);
        }
        $client = $this->session->get('new_client');
        $this->session->set('new_client', null);
        return $this->page($this->tr('Assistants'), 'assistants', [
            'tokens' => $this->tokens()->all(), 'newToken' => is_string($new) ? $new : null,
            'grants' => $this->oauth()->grants(), 'clients' => $this->oauth()->manualClients(),
            'newClient' => is_array($client) ? $client : null, 'oauthUrls' => OAuthServer::urls($this->app, $this->req),
            'mcpLocked' => $this->mcp()->lockedOff(),
        ]);
    }

    /** The consent screen an assistant sends the person to (oauth.php?authorize forwards here). */
    private function rGetAuthorize(): Response
    {
        return $this->consent(array_diff_key($this->req->query, ['r' => 1]));
    }

    private function rPostAuthorize(): Response
    {
        $fields = ['client_id', 'redirect_uri', 'state', 'response_type', 'code_challenge', 'code_challenge_method', 'resource'];
        $q = array_intersect_key($this->req->post, array_flip($fields));
        if ($off = $this->mcpOffForConsent()) {
            return $off;
        }
        $urls = OAuthServer::urls($this->app, $this->req);
        try {
            $request = $this->oauth()->checkRequest($q, $urls['mcp']);
        } catch (OAuthError $e) {
            return $this->consentError($e, $urls['issuer']);
        }
        $client = $request['client'];
        if ($this->req->input('decision') !== 'approve') {
            return $this->backToApp($client, OAuth::redirectUrl($request['redirect_uri'], ['error' => 'access_denied', 'state' => $request['state']], $urls['issuer']), false);
        }
        $code = $this->oauth()->approve($request, (string) $this->user());
        $this->db->audit('admin', 'oauth-approve', (string) $client['name'], $this->user());
        return $this->backToApp($client, OAuth::redirectUrl($request['redirect_uri'], ['code' => $code, 'state' => $request['state']], $urls['issuer']), true);
    }

    private function consent(array $q): Response
    {
        if ($off = $this->mcpOffForConsent()) {
            return $off;
        }
        $urls = OAuthServer::urls($this->app, $this->req);
        try {
            $request = $this->oauth()->checkRequest($q, $urls['mcp']);
        } catch (OAuthError $e) {
            return $this->consentError($e, $urls['issuer']);
        }
        if (!Users::atLeast($this->role(), OAuth::APPROVER_ROLE)) {
            return $this->page($this->tr('Connect an assistant'), 'message', ['message' => $this->tr('Only editors and administrators can connect an assistant. Ask an administrator to connect it for you.'), 'error' => true], 403);
        }
        return $this->page($this->tr('Connect an assistant'), 'authorize', ['request' => $request, 'query' => $q]);
    }

    /**
     * A page that sends the browser on to the app. Not a redirect: browsers apply the admin's form-action 'self'
     * policy to redirects that follow a form post, which would block the way back to the app's address.
     */
    private function backToApp(array $client, string $url, bool $approved): Response
    {
        $r = $this->page($this->tr('Connect an assistant'), 'authorize-done', ['client' => $client, 'url' => $url, 'approved' => $approved,
            'host' => (string) (parse_url($url, PHP_URL_HOST) ?: parse_url($url, PHP_URL_SCHEME))]);
        return new Response($r->status, $r->body, $r->headers + ['Refresh' => '0; url=' . $url]);
    }

    private function rPostOauthRevoke(): Response
    {
        $this->oauth()->revokeGrant($this->req->input('id'));
        $this->db->audit('admin', 'oauth-revoke', $this->req->input('id'), $this->user());
        return $this->done('assistants', $this->tr('The connection was ended. The assistant has lost access, and has to sign in again to come back.'));
    }

    private function rPostOauthClientAdd(): Response
    {
        $redirect = $this->checkedRedirect();
        if (OAuth::cleanName($this->req->input('name')) === '') {
            throw new LouException($this->tr('Give the app a name, e.g. Copilot Studio – website agent'));
        }
        ['client' => $c, 'secret' => $secret] = $this->oauth()->register(['client_name' => $this->req->input('name'),
            'redirect_uris' => $redirect === '' ? [] : [$redirect]], false, $this->user());
        $this->db->audit('admin', 'oauth-client-add', (string) $c['name'], $this->user());
        $this->enableMcpFromForm();
        $this->session->set('new_client', ['id' => $c['id'], 'secret' => $secret, 'name' => $c['name']]);
        return Response::redirect($this->self() . '?r=assistants#app-credentials');
    }

    private function rPostOauthClientRedirect(): Response
    {
        $this->oauth()->setRedirect($this->req->input('id'), $this->checkedRedirect());
        $this->db->audit('admin', 'oauth-client-redirect', $this->req->input('id'), $this->user());
        return $this->done('assistants', $this->tr('Saved the return address.'));
    }

    private function checkedRedirect(): string
    {
        $uri = trim($this->req->input('redirect_uri'));
        if ($uri !== '' && !OAuth::validRedirect($uri)) {
            throw new LouException($this->tr('That is not a usable return address. Paste the redirect URL the app shows (it starts with https://).'));
        }
        return $uri;
    }

    private function rPostOauthClientDelete(): Response
    {
        $this->oauth()->deleteClient($this->req->input('id'));
        $this->db->audit('admin', 'oauth-client-delete', $this->req->input('id'), $this->user());
        return $this->done('assistants', $this->tr('The app credentials were deleted. Assistants connected with them have lost access.'));
    }

    private function rPostTokenAdd(): Response
    {
        $token = $this->tokens()->create($this->req->input('name'), $this->user());
        $this->db->audit('admin', 'token-add', $this->req->input('name'), $this->user());
        $this->enableMcpFromForm();
        $this->session->set('new_token', $token);
        return Response::redirect($this->self() . '?r=assistants');
    }

    private function rPostTokenRevoke(): Response
    {
        $this->tokens()->revoke($this->req->input('id'));
        $this->db->audit('admin', 'token-revoke', $this->req->input('id'), $this->user());
        return $this->done('assistants', $this->tr('The token was revoked. The assistant using it has lost access.'));
    }

    /** Settings → MCP: on or off (for how long), and what assistants may use. */
    private function rGetMcp(): Response
    {
        $mcp = $this->mcp();
        return $this->page($this->tr('MCP'), 'mcp', [
            'mcp'        => $mcp->state(),
            'mcpLocked'  => $mcp->lockedOff(),
            'assistants' => $mcp->hasAssistants(),
            'oauthUrls'  => OAuthServer::urls($this->app, $this->req),
        ]);
    }

    /** Turn on (for a while, or until turned off) or off. One click from the top bar, Settings → MCP or AI assistants. */
    private function rPostMcpSwitch(): Response
    {
        // back to the page the button was on (its query string; only admin pages that need a login)
        parse_str($this->req->input('back'), $q);
        $route = is_string($q['r'] ?? null) ? $q['r'] : '';
        $back = array_key_exists("GET $route", self::ROUTES) && self::ROUTES["GET $route"] !== null
            ? http_build_query(array_filter($q, 'is_string'), '', '&', PHP_QUERY_RFC3986) : 'r=mcp';
        if ($this->req->input('mcp') === 'off') {
            $this->mcp()->disable((string) $this->user());
            return $this->doneAt($back, $this->tr('MCP is off. Assistants can\'t reach the site until it is turned on again.'));
        }
        $seconds = $this->enableMcp();
        return $this->doneAt($back, $seconds > 0
            ? $this->tr('MCP is on for {duration}. It turns itself off after that.', ['duration' => $this->durationName($seconds)])
            : $this->tr('MCP is on until you turn it off.'));
    }

    /** Saves which connection methods and tool groups assistants may use. */
    private function rPostMcpSettings(): Response
    {
        $options = [];
        foreach (array_keys(McpSwitch::OPTIONS) as $k) {
            $options[$k] = $this->req->input($k) === '1';
        }
        if (!$options['oauth'] && !$options['tokens']) {
            throw new LouException($this->tr('Leave at least one way to connect on: signing in or tokens. To keep every assistant out, turn MCP off instead.'));
        }
        $changed = $this->mcp()->configure($options, (string) $this->user());
        return $this->done('mcp#options', $changed ? $this->tr('Saved.') : $this->tr('Nothing changed.'));
    }

    /** Turns MCP on for the duration chosen in the form. @return int seconds, 0 = until turned off */
    private function enableMcp(): int
    {
        $mcp = $this->mcp();
        if ($mcp->lockedOff()) {
            throw new LouException($this->tr('MCP is switched off in .env.php (\'mcp\' => false). Remove that line to turn it on here.'));
        }
        $duration = $this->req->input('duration');
        if (!array_key_exists($duration, McpSwitch::DURATIONS)) {
            throw new LouException($this->tr('Unknown setting'));
        }
        $seconds = McpSwitch::DURATIONS[$duration];
        $mcp->enable($seconds, (string) $this->user());
        return $seconds;
    }

    /** "Also turn on MCP" on the token and app credential forms. */
    private function enableMcpFromForm(): void
    {
        if ($this->req->input('mcp_on') === '1' && !$this->mcp()->on()) {
            $this->enableMcp();
        }
    }

    private function durationName(int $seconds): string
    {
        return match ($seconds) {
            3600 => $this->tr('1 hour'), 14400 => $this->tr('4 hours'), 86400 => $this->tr('1 day'), 604800 => $this->tr('7 days'),
            default => McpSwitch::durationLabel($seconds),
        };
    }

    /** The consent screen while MCP or signing in is off (oauth.php is a 404 then, so this is only reached by hand). */
    private function mcpOffForConsent(): ?Response
    {
        $state = $this->mcp()->state();
        if ($state['enabled'] && $state['oauth']) {
            return null;
        }
        $message = $this->role() === 'admin'
            ? $this->tr('Assistants can\'t connect right now: MCP or signing in is switched off. Turn it on under Settings → MCP, then connect the assistant again.')
            : $this->tr('Assistants can\'t connect right now: MCP or signing in is switched off. Ask an administrator to turn it on.');
        return $this->page($this->tr('Connect an assistant'), 'message', ['message' => $message, 'error' => true], 403);
    }
}
