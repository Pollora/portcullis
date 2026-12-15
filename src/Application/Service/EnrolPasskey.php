<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyEnrolment;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use SensitiveParameter;

/**
 * Adds passkeys to an account, and takes them away: hands the browser what to
 * create a key with, then keeps the key once its answer is checked.
 *
 * Only call {@see self::options()} once the account proved itself in the same
 * request: the challenge it issues is what allows the answer to be kept.
 */
final class EnrolPasskey
{
    public function __construct(
        private readonly PasskeyStorePort $passkeys,
        private readonly PasskeyVerifierPort $verifier,
        private readonly PasskeyChallenges $challenges,
        private readonly ClockPort $clock,
        private readonly TrustedBrowsers $browsers,
        private readonly SecondFactorEventsPort $events,
    ) {}

    /**
     * Whether answers can be checked: the library is installed.
     */
    public function isAvailable(): bool
    {
        return $this->verifier->isAvailable();
    }

    /**
     * What `navigator.credentials.create()` is given, with a new challenge.
     *
     * @param  string  $flow  Secret token of the session.
     * @param  string  $site  Name of the site, shown by the authenticator.
     * @param  string  $login  Login of the account.
     * @param  string  $displayName  Name of the person.
     * @return array<string, mixed>
     */
    public function options(int $userId, #[SensitiveParameter] string $flow, PasskeyRelyingParty $party, string $site, string $login, string $displayName): array
    {
        $challenge = $this->challenges->issue($userId, PasskeyChallenges::ENROL, $flow);

        return $party->ceremony($challenge)->creationOptions($site, $this->passkeys->passkeyUserHandle($userId), $login, $displayName, $this->passkeys->passkeys($userId));
    }

    /**
     * Keeps the key the browser created, once.
     *
     * Adding a key forgets the trusted browsers: whoever added it may want every
     * other browser to prove itself again.
     *
     * @param  string  $answer  What the browser returned, in JSON.
     * @param  string  $name  Name typed for the key.
     * @param  string  $defaultName  Name given when none is typed.
     */
    public function confirm(int $userId, string $answer, #[SensitiveParameter] string $flow, PasskeyRelyingParty $party, string $name, string $defaultName): PasskeyEnrolment
    {
        $challenge = $this->challenges->take($userId, PasskeyChallenges::ENROL, $flow);

        if ($challenge === null) {
            return PasskeyEnrolment::Rejected;
        }

        $created = $this->verifier->register($answer, $party->ceremony($challenge), $this->passkeys->passkeyUserHandle($userId));

        if (! $created instanceof Passkey) {
            return PasskeyEnrolment::Rejected;
        }

        $kept = new Passkey(
            $created->id,
            $created->publicKey,
            $created->counter,
            $party->id,
            Passkey::nameFrom($name, $defaultName),
            $this->clock->now(),
            null,
            $created->transports,
            $created->aaguid,
            $created->discoverable,
        );

        if (! $this->passkeys->addPasskey($userId, $kept)) {
            return PasskeyEnrolment::AlreadyKnown;
        }

        $this->browsers->forget($userId);
        $this->events->enabled($userId, method: TwoFactorPolicy::PASSKEY);

        return PasskeyEnrolment::Added;
    }

    /**
     * @return list<Passkey> The keys of the account, the oldest first.
     */
    public function keys(int $userId): array
    {
        return $this->passkeys->passkeys($userId);
    }

    /**
     * @param  string  $id  Identifier of the key, in base64url as the screen shows it.
     * @return bool Whether this call removed it.
     */
    public function remove(int $userId, string $id): bool
    {
        $bytes = Passkey::decode($id);

        return $bytes !== null && $this->passkeys->removePasskey($userId, $bytes);
    }
}
