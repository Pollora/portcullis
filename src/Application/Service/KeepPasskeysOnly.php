<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\CodeMethodEventsPort;
use Pollora\Portcullis\Port\Out\CodeMethodStorePort;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * Takes the method that gives codes away from an account that has a passkey of
 * this domain, which then signs in with its passkeys alone.
 *
 * Recovery codes are what gets the account in when its passkeys are lost: when
 * none is left, new ones are made, so that the account is never left with
 * passkeys and nothing else.
 */
final class KeepPasskeysOnly
{
    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly AccountFactors $standing,
        private readonly CodeMethodStorePort $store,
        private readonly CodeMethodEventsPort $events,
        private readonly SecondFactorMethodsPort $methods,
        private readonly RenewRecoveryCodes $codes,
    ) {}

    /**
     * Whether the account may give up its method: it has one, and a passkey that
     * answers on this domain.
     */
    public function allows(int $userId, PasskeyRelyingParty $party): bool
    {
        return $this->standing->hasCodeMethod($userId) && $this->standing->hasUsablePasskey($userId, $party);
    }

    /**
     * @return list<string>|null The new recovery codes, to show this once, when
     *                           none was left; an empty list when the old ones
     *                           were kept; null when it is not allowed.
     */
    public function apply(int $userId, PasskeyRelyingParty $party): ?array
    {
        if (! $this->allows($userId, $party)) {
            return null;
        }

        $method = $this->factors->method($userId);
        $removed = match (true) {
            $method !== null => 'added',
            $this->factors->usesEmail($userId) => 'email',
            default => 'totp',
        };

        $this->store->forgetCodeMethod($userId);

        if ($method !== null) {
            $this->methods->find($method)?->forget($userId);
        }

        $this->events->codeMethodRemoved($userId, $removed);

        return $this->factors->recoveryCodeHashes($userId) === [] ? $this->codes->renew($userId) : [];
    }
}
