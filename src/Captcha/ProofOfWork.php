<?php

declare(strict_types=1);

namespace Lou\Captcha;

use Lou\Db\Database;

/**
 * The built-in spam check: a proof-of-work puzzle, no outside service and nothing for the visitor to click.
 *
 * The server picks a random number up to maxnumber and sends sha256(salt . number) plus an HMAC signature of that
 * hash. The browser (stubs/_lou/captcha.js) tries numbers from 0 until the hash matches and sends the number back.
 * That costs a browser a fraction of a second, but makes every guess or spam post cost the sender CPU time, and
 * scripts that don't run JavaScript can't answer at all.
 *
 * The format follows ALTCHA's original (v1, SHA-256) challenge format: {algorithm, challenge, maxnumber, salt,
 * signature} in, base64 JSON {algorithm, challenge, number, salt, signature} back. The expiry and what the puzzle is
 * for (login, a form id) are part of the salt, so they are covered by the hash and can't be changed. Each solved
 * puzzle works once (its signature is remembered in rate_limits until it expires).
 */
final class ProofOfWork implements Captcha
{
    public const FIELD = 'pow';
    /** Seconds a puzzle stays valid. Forms fetch theirs when the visitor starts typing. */
    public const TTL = 1800;

    public function __construct(
        private readonly string $key,
        private readonly ?Database $db,
        private readonly int $maxNumber = 100000,
        private readonly string $purpose = '',
        private readonly ?int $now = null,
    ) {
    }

    public function field(): string
    {
        return self::FIELD;
    }

    /** @return array{algorithm: string, challenge: string, maxnumber: int, salt: string, signature: string} */
    public function challenge(): array
    {
        $salt = bin2hex(random_bytes(12)) . '?' . http_build_query(['expires' => $this->time() + self::TTL, 'for' => $this->purpose], '', '&', PHP_QUERY_RFC3986);
        $challenge = hash('sha256', $salt . random_int(0, $this->maxNumber));
        return ['algorithm' => 'SHA-256', 'challenge' => $challenge, 'maxnumber' => $this->maxNumber, 'salt' => $salt, 'signature' => $this->sign($challenge)];
    }

    public function verify(string $token, string $ip): bool
    {
        if ($token === '' || strlen($token) > 2048) {
            return false;
        }
        $p = json_decode((string) base64_decode($token, true), true);
        if (!is_array($p) || ($p['algorithm'] ?? '') !== 'SHA-256' || !is_int($p['number'] ?? null) || $p['number'] < 0
            || !is_string($p['salt'] ?? null) || !is_string($p['challenge'] ?? null) || !is_string($p['signature'] ?? null)) {
            return false;
        }
        parse_str(explode('?', $p['salt'], 2)[1] ?? '', $params);
        if ((int) ($params['expires'] ?? 0) < $this->time() || ($params['for'] ?? null) !== $this->purpose) {
            return false;
        }
        if (!hash_equals($this->sign($p['challenge']), $p['signature']) || !hash_equals($p['challenge'], hash('sha256', $p['salt'] . $p['number']))) {
            return false;
        }
        if ($this->db !== null) {
            // each puzzle works once
            // (check and insert in one write transaction, so parallel requests can't both pass the check)
            $key = 'pow|' . substr($p['signature'], 0, 32);
            $own = !$this->db->pdo->inTransaction();
            if ($own) {
                $this->db->pdo->exec('BEGIN IMMEDIATE');
            }
            try {
                if ((int) $this->db->run('SELECT COUNT(*) FROM rate_limits WHERE key = ?', [$key])->fetchColumn() > 0) {
                    return false;
                }
                $this->db->run('INSERT INTO rate_limits (key, ts) VALUES (?, ?)', [$key, $this->time()]);
            } finally {
                if ($own) {
                    $this->db->pdo->exec('COMMIT');
                }
            }
        }
        return true;
    }

    private function sign(string $challenge): string
    {
        return hash_hmac('sha256', $challenge, $this->key);
    }

    private function time(): int
    {
        return $this->now ?? time();
    }
}
