<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\PasskeyCeremony;
use Pollora\Portcullis\Domain\Model\PasskeyClaim;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\PasskeyDirectoryPort;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;
use SensitiveParameter;

/**
 * Lets a passkey open an account on its own: nobody is named, the key is.
 *
 * The browser is handed a challenge and no list of keys, so the page says
 * nothing about any account. What it brings back names the account (the handle
 * the authenticator keeps with the key) and the key; both are looked up, then
 * the signature is checked. Two steps, so that the caller can count wrong
 * answers against the account once it is known, as it does for codes
 * ({@see VerifySecondFactor::counted()}).
 *
 * Whatever the reason, the answer is a plain `null` or `false`: nothing tells an
 * unknown handle, an unknown key and a wrong signature apart.
 */
final class SignInWithoutPassword
{
    public function __construct(
        private readonly PasskeyStorePort $passkeys,
        private readonly PasskeyDirectoryPort $directory,
        private readonly PasskeyVerifierPort $verifier,
        private readonly AnonymousPasskeyChallenges $challenges,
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
     * What `navigator.credentials.get()` is given, and the token to keep apart
     * from the page (in a cookie) to answer it.
     *
     * @return array{token: string, options: array<string, mixed>}
     */
    public function options(PasskeyRelyingParty $party): array
    {
        [$token, $challenge] = $this->challenges->issue();

        return ['token' => $token, 'options' => $party->ceremony($challenge)->requestOptions([])];
    }

    /**
     * The account and key an answer names, once the challenge it answers is
     * spent: spent even when nothing comes of it, so that no answer is tried twice.
     *
     * Only the keys made for this domain that may open an account alone count.
     *
     * @param  string  $answer  The assertion the browser returned, in JSON.
     * @param  string  $token  The token {@see self::options()} gave.
     */
    public function claim(string $answer, #[SensitiveParameter] string $token, PasskeyRelyingParty $party): ?PasskeyClaim
    {
        $challenge = $this->challenges->take($token);
        $id = PasskeyCeremony::credentialOf($answer);
        $handle = PasskeyCeremony::userHandleOf($answer);
        $userId = $challenge === null || $id === null || $handle === null ? null : $this->directory->userIdForHandle($handle);

        if ($userId === null) {
            return null;
        }

        foreach ($this->passkeys->passkeys($userId) as $key) {
            if ($key->rpId === $party->id && $key->mayOpenAlone() && hash_equals($key->id, $id)) {
                return new PasskeyClaim($userId, $key, (string) $challenge);
            }
        }

        return null;
    }

    /**
     * Whether the answer proves the account with the key it names, once.
     *
     * The key is kept with the counter it reported, provided no other request
     * changed it meanwhile.
     */
    public function prove(PasskeyClaim $claim, string $answer, PasskeyRelyingParty $party): bool
    {
        $counter = $this->verifier->verify($answer, $party->ceremony($claim->challenge), $claim->key, $this->passkeys->passkeyUserHandle($claim->userId));

        return $counter !== null
            && $claim->key->accepts($counter)
            && $this->passkeys->replacePasskey($claim->userId, $claim->key, $claim->key->usedAt($counter, $this->clock->now()));
    }
}
