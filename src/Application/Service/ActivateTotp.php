<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\Totp;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\SecretCipherPort;

/**
 * Turns on the authenticator of an account, once it has proved it holds the key.
 *
 * Nothing is stored before a valid code: a key that was scanned wrong, or not at
 * all, can never lock its owner out.
 */
final class ActivateTotp
{
    public function __construct(
        private readonly SecondFactorStorePort $store,
        private readonly SecretCipherPort $cipher,
        private readonly ClockPort $clock,
    ) {}

    /**
     * @param  TotpSecret  $secret  Key the account was shown.
     * @param  string  $code  Code its app answers with.
     * @return bool Whether the code was right and the authenticator is now on.
     */
    public function activate(int $userId, TotpSecret $secret, string $code): bool
    {
        $step = Totp::matchingStep($secret, $code, $this->clock->now());

        if ($step === null) {
            return false;
        }

        $this->store->saveTotp($userId, $this->cipher->seal($secret->toBase32(), $userId), $step);

        return true;
    }
}
