<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\PendingLogin;
use Pollora\Portcullis\Port\Out\PendingLoginStorePort;

/**
 * Pending sign-ons as network-wide transients.
 *
 * A transient lost to a cache flush only means typing the password again.
 */
final class TransientPendingLoginStore implements PendingLoginStorePort
{
    private const string PREFIX = 'portcullis_login_';

    public function save(string $key, PendingLogin $login, int $lifetime): void
    {
        set_site_transient($this->name($key), [
            'user' => $login->userId,
            'remember' => $login->remember,
            'redirect' => $login->redirectTo,
            'interim' => $login->interim,
            'fingerprint' => $login->passwordFingerprint,
            'expires' => $login->expiresAt,
            'enrolled' => $login->enrolled,
        ], $lifetime);
    }

    public function find(string $key): ?PendingLogin
    {
        $data = get_site_transient($this->name($key));

        if (! is_array($data)
            || ! is_int($data['user'] ?? null)
            || ! is_bool($data['remember'] ?? null)
            || ! is_string($data['redirect'] ?? null)
            || ! is_bool($data['interim'] ?? null)
            || ! is_string($data['fingerprint'] ?? null)
            || ! is_int($data['expires'] ?? null)
            || ! is_bool($data['enrolled'] ?? null)
        ) {
            return null;
        }

        return new PendingLogin($data['user'], $data['remember'], $data['redirect'], $data['interim'], $data['fingerprint'], $data['expires'], $data['enrolled']);
    }

    public function delete(string $key): bool
    {
        return delete_site_transient($this->name($key));
    }

    /**
     * Site transient names are limited to 167 characters.
     */
    private function name(string $key): string
    {
        return self::PREFIX.$key;
    }
}
