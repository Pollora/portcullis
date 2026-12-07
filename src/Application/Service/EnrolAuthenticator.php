<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\SecretCipherPort;

/**
 * Sets an authenticator app up: shows a key, and keeps it once a code proves the
 * app holds it.
 *
 * Until then the key stays on the server, encrypted, apart from any proven one.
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
     * The key to show. The same one until it is proven, so that reloading the
     * page does not undo a scan.
     *
     * @throws MissingEncryptionKeyException
     */
    public function key(int $userId): TotpSecret
    {
        $secret = $this->pending($userId);

        if (! $secret instanceof TotpSecret) {
            $secret = TotpSecret::fromBytes(random_bytes(TotpSecret::GENERATED_BYTES));
            $this->factors->saveCandidate($userId, $this->cipher->seal($secret->toBase32(), $userId));
        }

        return $secret;
    }

    /**
     * @return list<string>|null The recovery codes, shown this once; `null` when the code is wrong.
     */
    public function confirm(int $userId, string $code): ?array
    {
        $secret = $this->pending($userId);

        if (! $secret instanceof TotpSecret || ! $this->activate->activate($userId, $secret, $code)) {
            return null;
        }

        $this->factors->dropCandidate($userId);

        $codes = $this->codes->generate($userId);
        $this->events->enabled($userId);

        return $codes;
    }

    private function pending(int $userId): ?TotpSecret
    {
        $sealed = $this->factors->candidate($userId);

        if ($sealed === null) {
            return null;
        }

        try {
            return TotpSecret::fromBase32($this->cipher->open($sealed, $userId));
        } catch (UndecryptableSecretException) {
            // Left over from other keys: start again.
            return null;
        }
    }
}
