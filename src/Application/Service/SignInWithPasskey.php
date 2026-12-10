<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyCeremony;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;
use SensitiveParameter;

/**
 * Lets a passkey stand for the code, at sign-on or to confirm a change: hands
 * the browser what to sign, then checks what it signed.
 *
 * Only the keys of the account made for this domain are asked for. The caller
 * counts each answer under the limit of wrong second factors
 * ({@see VerifySecondFactor::counted()}), as it does for codes.
 */
final class SignInWithPasskey
{
    public function __construct(
        private readonly PasskeyStorePort $passkeys,
        private readonly PasskeyVerifierPort $verifier,
        private readonly PasskeyChallenges $challenges,
        private readonly ClockPort $clock,
    ) {}

    /**
     * Whether answers can be checked: the library is installed.
     */
    public function isAvailable(): bool
    {
        return $this->verifier->isAvailable();
    }

    /**
     * What `navigator.credentials.get()` is given, with a new challenge.
     *
     * @param  string  $flow  Secret token of the sign-on, or of the session for a change.
     * @param  string  $purpose  {@see PasskeyChallenges::SIGN_IN} or {@see PasskeyChallenges::CONFIRM}:
     *                           an answer only counts for what it was asked for.
     * @return array<string, mixed>|null `null` when the account has no key for
     *                                   this domain: no challenge is issued then.
     */
    public function options(int $userId, #[SensitiveParameter] string $flow, PasskeyRelyingParty $party, string $purpose = PasskeyChallenges::SIGN_IN): ?array
    {
        $keys = $this->keysFor($userId, $party);

        if ($keys === []) {
            return null;
        }

        return $party->ceremony($this->challenges->issue($userId, $purpose, $flow))->requestOptions($keys);
    }

    /**
     * Whether an answer proves the account with one of its keys, once.
     *
     * The challenge is spent before anything else is checked, so that an
     * answer refused for any reason cannot be tried again. The key is then
     * kept with the counter it reported, provided no other request changed it
     * meanwhile.
     *
     * @param  string  $answer  The assertion the browser returned, in JSON.
     * @param  string  $flow  Secret token of the sign-on, or of the session for a change.
     * @param  string  $purpose  What the answer was asked for, as given to {@see self::options()}.
     */
    public function confirm(int $userId, string $answer, #[SensitiveParameter] string $flow, PasskeyRelyingParty $party, string $purpose = PasskeyChallenges::SIGN_IN): bool
    {
        $challenge = $this->challenges->take($userId, $purpose, $flow);
        $id = PasskeyCeremony::credentialOf($answer);
        $key = $challenge === null || $id === null ? null : $this->find($userId, $party, $id);

        if (! $key instanceof Passkey) {
            return false;
        }

        $counter = $this->verifier->verify($answer, $party->ceremony($challenge), $key, $this->passkeys->passkeyUserHandle($userId));

        return $counter !== null
            && $key->accepts($counter)
            && $this->passkeys->replacePasskey($userId, $key, $key->usedAt($counter, $this->clock->now()));
    }

    private function find(int $userId, PasskeyRelyingParty $party, string $id): ?Passkey
    {
        foreach ($this->keysFor($userId, $party) as $key) {
            if (hash_equals($key->id, $id)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @return list<Passkey>
     */
    private function keysFor(int $userId, PasskeyRelyingParty $party): array
    {
        return array_values(array_filter($this->passkeys->passkeys($userId), static fn (Passkey $key): bool => $key->rpId === $party->id));
    }
}
