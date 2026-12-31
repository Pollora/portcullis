<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\LoginStepPort;

/**
 * Keeps the token of a pending sign-on in a cookie scripts cannot read.
 *
 * Never in the URL: query strings end up in server logs and referrers. The
 * cookie is also what ties the second step to the browser that typed the
 * password.
 */
final class CookieLoginStep implements LoginStepPort
{
    private const string NAME = 'portcullis_pending';

    public function token(): ?string
    {
        return $this->read($this->name(self::NAME));
    }

    public function giveToken(string $token, int $expiresAt): void
    {
        $this->send($this->name(self::NAME), $token, $expiresAt);
    }

    public function takeTokenBack(): void
    {
        $this->send($this->name(self::NAME), '', 1);
    }

    public function trustedToken(int $userId): ?string
    {
        return $this->read($this->trustedName($userId));
    }

    public function giveTrustedToken(int $userId, string $token, int $expiresAt): void
    {
        $this->send($this->trustedName($userId), $token, $expiresAt);
    }

    public function redirect(string $url): never
    {
        wp_safe_redirect($url);

        exit;
    }

    public function stop(): never
    {
        exit;
    }

    /**
     * One cookie per account, so that people sharing a browser keep theirs.
     */
    private function trustedName(int $userId): string
    {
        return $this->name('portcullis_trusted_'.substr(hash('sha256', 'portcullis-trusted|'.$userId), 0, 16));
    }

    /**
     * Over HTTPS the name carries `__Host-`, with which a browser takes the
     * cookie only when this very host set it: a page of a sibling subdomain
     * cannot plant a token of its own.
     */
    private function name(string $base): string
    {
        return (is_ssl() ? '__Host-' : '').$base;
    }

    private function read(string $name): ?string
    {
        $token = $_COOKIE[$name] ?? null;

        return is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1 ? $token : null;
    }

    private function send(string $name, string $value, int $expiresAt): void
    {
        setcookie($name, $value, [
            'expires' => $expiresAt,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
}
