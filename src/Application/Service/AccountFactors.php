<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * What protects an account, asked the same way by every screen: a method that
 * gives codes, passkeys, or passkeys alone.
 */
final class AccountFactors
{
    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly PasskeyStorePort $passkeys,
    ) {}

    /**
     * An authenticator app, codes by email or a method a plugin added.
     */
    public function hasCodeMethod(int $userId): bool
    {
        return $this->factors->totpSecret($userId) !== null || $this->factors->usesEmail($userId) || $this->factors->method($userId) !== null;
    }

    /**
     * Passkeys, and no method that gives codes: only a passkey or a recovery
     * code gets the account in.
     */
    public function isPasskeyOnly(int $userId): bool
    {
        return ! $this->hasCodeMethod($userId) && $this->passkeys->passkeys($userId) !== [];
    }

    /**
     * Whether one of its passkeys belongs to this site's domain: a key made for
     * another domain cannot answer here.
     */
    public function hasUsablePasskey(int $userId, PasskeyRelyingParty $party): bool
    {
        return array_filter($this->passkeys->passkeys($userId), static fn (Passkey $key): bool => $key->rpId === $party->id) !== [];
    }
}
