<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\PasskeyLoginTokenPort;

/**
 * The token in a cookie that scripts cannot read and other sites cannot send.
 */
final class CookiePasskeyLoginToken implements PasskeyLoginTokenPort
{
    public const string NAME = 'portcullis_passkey_login';

    public function token(): ?string
    {
        $token = $_COOKIE[self::NAME] ?? null;

        return is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1 ? $token : null;
    }

    public function give(string $token, int $expiresAt): void
    {
        $this->send($token, $expiresAt);
    }

    public function forget(): void
    {
        $this->send('', 1);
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
