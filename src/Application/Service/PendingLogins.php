<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\PendingLogin;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\PendingLoginStorePort;

/**
 * Opens, reads and closes the sign-ons waiting for their second factor.
 *
 * The browser holds a random token; only its hash is kept, so that reading the
 * storage does not let anybody resume a sign-on.
 */
final class PendingLogins
{
    /**
     * Seconds to find the phone and type the code.
     */
    public const int LIFETIME = 600;

    public function __construct(
        private readonly PendingLoginStorePort $store,
        private readonly ClockPort $clock,
    ) {}

    /**
     * @return string The token to hand to the browser.
     */
    public function open(int $userId, bool $remember, string $redirectTo, bool $interim, string $passwordFingerprint): string
    {
        $token = bin2hex(random_bytes(32));

        $this->store->save(
            $this->key($token),
            new PendingLogin($userId, $remember, $redirectTo, $interim, $passwordFingerprint, $this->clock->now() + self::LIFETIME),
            self::LIFETIME,
        );

        return $token;
    }

    /**
     * Records that the account has just set its second factor up, and gives it
     * time again to save its recovery codes.
     */
    public function markEnrolled(string $token, PendingLogin $login): void
    {
        $this->store->save(
            $this->key($token),
            new PendingLogin($login->userId, $login->remember, $login->redirectTo, $login->interim, $login->passwordFingerprint, $this->clock->now() + self::LIFETIME, true),
            self::LIFETIME,
        );
    }

    public function find(string $token): ?PendingLogin
    {
        $login = $this->store->find($this->key($token));

        return $login instanceof PendingLogin && $login->expiresAt > $this->clock->now() ? $login : null;
    }

    /**
     * @return bool Whether this call is the one that closed it: a session is granted only then.
     */
    public function close(string $token): bool
    {
        return $this->store->delete($this->key($token));
    }

    private function key(string $token): string
    {
        return hash('sha256', $token);
    }
}
