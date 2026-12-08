<?php

declare(strict_types=1);

namespace Lou\Http;

final class Response
{
    /** @param array<string, string|list<string>> $headers a list sends the header once per value (several Set-Cookie) */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
    ) {
    }

    public static function json(int $status, array $data): self
    {
        return new self($status, (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [
            'Content-Type' => 'application/json; charset=utf-8',
        ]);
    }

    public static function redirect(string $url): self
    {
        return new self(303, '', ['Location' => $url]);
    }

    public static function html(int $status, string $html): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /** The same response with one more Set-Cookie header (cookies already set stay). */
    public function withCookie(string $cookie): self
    {
        $headers = $this->headers;
        $headers['Set-Cookie'] = isset($headers['Set-Cookie']) ? [...(array) $headers['Set-Cookie'], $cookie] : $cookie;
        return new self($this->status, $this->body, $headers);
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($this->headers as $k => $values) {
            foreach ((array) $values as $v) {
                // replace=false for Set-Cookie: it must not replace the session cookie PHP already queued
                header("$k: " . str_replace(["\r", "\n"], '', (string) $v), strcasecmp($k, 'Set-Cookie') !== 0);
            }
        }
        echo $this->body;
    }
}
