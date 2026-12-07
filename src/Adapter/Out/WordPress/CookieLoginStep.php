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
        $token = $_COOKIE[self::NAME] ?? null;

        return is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1 ? $token : null;
    }

    public function giveToken(string $token, int $expiresAt): void
    {
        $this->send($token, $expiresAt);
    }

    public function takeTokenBack(): void
    {
        $this->send('', 1);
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

    private function send(string $value, int $expiresAt): void
    {
        setcookie(self::NAME, $value, [
            'expires' => $expiresAt,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
}
