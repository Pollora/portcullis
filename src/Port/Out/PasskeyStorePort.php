<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\Passkey;

/**
 * Keeps the passkeys of each account, in addition to its other second factor.
 *
 * An account with a passkey has a second factor: {@see SecondFactorStorePort::hasSecondFactor()}
 * says so, and {@see SecondFactorStorePort::forget()} removes them too.
 *
 * @internal Implemented by the bundled stores. {@see SecondFactorStorePort} is
 *           kept as it was published.
 */
interface PasskeyStorePort
{
    /**
     * @return list<Passkey> The oldest first.
     */
    public function passkeys(int $userId): array;

    /**
     * The opaque handle authenticators know the account by, made once.
     *
     * Random rather than the account ID, which would tell whoever reads a key
     * which account it opens.
     *
     * @return string 32 bytes.
     */
    public function passkeyUserHandle(int $userId): string;

    /**
     * @return bool `false` when the account already has a key of that identifier.
     */
    public function addPasskey(int $userId, Passkey $passkey): bool;

    /**
     * @return bool Whether this call is the one that removed it.
     */
    public function removePasskey(int $userId, string $id): bool;

    /**
     * Replaces a key by its updated self, provided it is still as it was read.
     *
     * @return bool `false` when another request changed or removed it meanwhile.
     */
    public function replacePasskey(int $userId, Passkey $was, Passkey $now): bool;

    /**
     * Keeps the challenge of the ceremony under way, replacing any earlier one.
     *
     * @param  string  $challenge  Opaque to the store.
     */
    public function savePasskeyChallenge(int $userId, string $challenge): void;

    /**
     * The challenge kept, as it was saved; `null` when there is none.
     */
    public function passkeyChallenge(int $userId): ?string;

    /**
     * Removes the challenge kept, provided it is still the one given.
     *
     * @return bool Whether this call is the one that removed it: of two requests
     *              answering the same challenge, only one gets `true`.
     */
    public function takePasskeyChallenge(int $userId, string $challenge): bool;
}
