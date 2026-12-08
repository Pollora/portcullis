<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\SecretCipherPort;
use SensitiveParameter;

/**
 * Sets an authenticator app up: shows a key, and keeps it once a code proves the
 * app holds it.
 *
 * Until then the key stays on the server, encrypted, apart from any proven one,
 * and belongs to the flow that showed it: a sign-on, or a session. Another flow
 * gets another key, so that nobody can note a key down for somebody else to prove.
 */
final class EnrolAuthenticator
{
    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly SecretCipherPort $cipher,
        private readonly ActivateTotp $activate,
        private readonly GenerateRecoveryCodes $codes,
        private readonly SecondFactorEventsPort $events,
    ) {}

    /**
     * The key to show. The same one within a flow until it is proven, so that
     * reloading the page does not undo a scan.
     *
     * @param  string  $flow  Secret token of the sign-on or the session.
     *
     * @throws MissingEncryptionKeyException
     */
    public function key(int $userId, #[SensitiveParameter] string $flow): TotpSecret
    {
        $secret = $this->pending($userId, $flow);

        if (! $secret instanceof TotpSecret) {
            $secret = TotpSecret::fromBytes(random_bytes(TotpSecret::GENERATED_BYTES));
            $this->factors->saveCandidate($userId, $this->cipher->seal(hash('sha256', $flow).':'.$secret->toBase32(), $userId));
        }

        return $secret;
    }

    /**
     * @return list<string>|null The recovery codes, shown this once; `null` when the code is wrong.
     */
    public function confirm(int $userId, string $code, #[SensitiveParameter] string $flow): ?array
    {
        $secret = $this->pending($userId, $flow);

        if (! $secret instanceof TotpSecret || ! $this->activate->activate($userId, $secret, $code)) {
            return null;
        }

        $this->factors->dropCandidate($userId);

        $codes = $this->codes->generate($userId);
        $this->events->enabled($userId);

        return $codes;
    }

    private function pending(int $userId, #[SensitiveParameter] string $flow): ?TotpSecret
    {
        $sealed = $this->factors->candidate($userId);

        if ($sealed === null) {
            return null;
        }

        try {
            [$owner, $key] = explode(':', $this->cipher->open($sealed, $userId), 2) + [1 => ''];

            return hash_equals(hash('sha256', $flow), $owner) ? TotpSecret::fromBase32($key) : null;
        } catch (UndecryptableSecretException) {
            // Left over from other keys: start again.
            return null;
        }
    }
}
