<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\PasskeyEnrolment;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use SensitiveParameter;

/**
 * Sets a passkey up as the first second factor of an account, with the
 * recovery codes that replace it when it is lost.
 *
 * Only for an account without any second factor: one that has one adds
 * passkeys with {@see EnrolPasskey}, after proving it. As with that class, only
 * call {@see self::options()} once the account proved itself in the same
 * request: the challenge it issues is what allows the answer to be kept.
 */
final class EnrolFirstPasskey
{
    public function __construct(
        private readonly EnrolPasskey $passkeys,
        private readonly GenerateRecoveryCodes $codes,
        private readonly SecondFactorStorePort $factors,
    ) {}

    /**
     * Whether answers can be checked: the library is installed.
     */
    public function isAvailable(): bool
    {
        return $this->passkeys->isAvailable();
    }

    /**
     * Whether the account may set its first passkey up: it has no second factor yet.
     */
    public function allows(int $userId): bool
    {
        return ! $this->factors->hasSecondFactor($userId);
    }

    /**
     * What `navigator.credentials.create()` is given, with a new challenge.
     *
     * @param  string  $flow  Secret token of the sign-on or of the session.
     * @param  string  $site  Name of the site, shown by the authenticator.
     * @param  string  $login  Login of the account.
     * @param  string  $displayName  Name of the person.
     * @return array<string, mixed>|null `null` when the account already has a second factor.
     */
    public function options(int $userId, #[SensitiveParameter] string $flow, PasskeyRelyingParty $party, string $site, string $login, string $displayName): ?array
    {
        if (! $this->allows($userId)) {
            return null;
        }

        return $this->passkeys->options($userId, $flow, $party, $site, $login, $displayName);
    }

    /**
     * Keeps the key the browser created, then makes the recovery codes.
     *
     * @param  string  $answer  What the browser returned, in JSON.
     * @param  string  $name  Name typed for the key.
     * @param  string  $defaultName  Name given when none is typed.
     * @return list<string>|null The recovery codes, to show this once; `null`
     *                           when the key was not kept, or the account
     *                           already had a second factor.
     */
    public function confirm(int $userId, string $answer, #[SensitiveParameter] string $flow, PasskeyRelyingParty $party, string $name, string $defaultName): ?array
    {
        // Before the key is kept: afterwards, the account has one.
        if (! $this->allows($userId)) {
            return null;
        }

        if ($this->passkeys->confirm($userId, $answer, $flow, $party, $name, $defaultName) !== PasskeyEnrolment::Added) {
            return null;
        }

        return $this->codes->generate($userId);
    }
}
