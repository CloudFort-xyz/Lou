<?php

declare(strict_types=1);

namespace Lou\Captcha;

use Lou\Http\HttpClient;

/** Cloudflare Turnstile, verified server-side. */
final class TurnstileCaptcha implements Captcha
{
    public function __construct(private readonly HttpClient $http, private readonly string $secret)
    {
    }

    public function field(): string
    {
        return 'cf-turnstile-response';
    }

    public function verify(string $token, string $ip): bool
    {
        if ($token === '' || strlen($token) > 2048) {
            return false;
        }
        $res = $this->http->request('POST', 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['secret' => $this->secret, 'response' => $token, 'remoteip' => $ip]));
        return ($res['status'] === 200) && (json_decode($res['body'], true)['success'] ?? false) === true;
    }

    /**
     * Asks the service whether the secret key is valid, by verifying a made-up answer: that fails either way, but a
     * wrong secret fails with "invalid-input-secret". Null when the secret is fine, else the reason.
     */
    public function checkSecret(): ?string
    {
        $res = $this->http->request('POST', 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
            ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query(['secret' => $this->secret, 'response' => 'key-check']));
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($data)) {
            return 'The service could not be reached. Try again later.';
        }
        $codes = (array) ($data['error-codes'] ?? []);
        return in_array('invalid-input-secret', $codes, true) || in_array('missing-input-secret', $codes, true) ? 'The secret key is not valid' : null;
    }
}
