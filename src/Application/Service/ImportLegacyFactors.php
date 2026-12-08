<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Exception\InvalidTotpSecretException;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Model\ImportOutcome;
use Pollora\Portcullis\Domain\Model\LegacyFactor;
use Pollora\Portcullis\Domain\Model\Totp;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\LegacyFactorsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\SecretCipherPort;

/**
 * Takes over the second factors of the Two Factor plugin, so that nobody has to
 * set theirs up again.
 *
 * An account that already has a second factor here is left alone, so running it
 * again is harmless. Nothing of the plugin is removed, and nobody is emailed.
 */
final class ImportLegacyFactors
{
    public function __construct(
        private readonly LegacyFactorsPort $legacy,
        private readonly SecondFactorStorePort $factors,
        private readonly SecretCipherPort $cipher,
        private readonly ClockPort $clock,
    ) {}

    /**
     * @param  bool  $dryRun  Say what would happen, write nothing.
     * @return array<int, ImportOutcome> By user ID.
     *
     * @throws MissingEncryptionKeyException Before anything is written.
     */
    public function import(bool $dryRun = false): array
    {
        $userIds = $this->legacy->userIds();

        if ($userIds === []) {
            return [];
        }

        // An installation without a key must fail before the first account.
        $this->cipher->seal('probe', 0);

        $outcomes = [];

        foreach ($userIds as $userId) {
            $factor = $this->legacy->find($userId);

            if ($factor instanceof LegacyFactor) {
                $outcomes[$userId] = $this->take($userId, $factor, $dryRun);
            }
        }

        return $outcomes;
    }

    private function take(int $userId, LegacyFactor $factor, bool $dryRun): ImportOutcome
    {
        if ($this->factors->hasSecondFactor($userId)) {
            return ImportOutcome::AlreadyProtected;
        }

        if ($factor->app) {
            try {
                $secret = TotpSecret::fromBase32($factor->key);
            } catch (InvalidTotpSecretException) {
                return ImportOutcome::UnreadableKey;
            }

            if (! $dryRun) {
                // The codes first: an interrupted run is then simply done again.
                $this->factors->replaceRecoveryCodes($userId, $factor->recoveryCodeHashes);
                // A code the plugin accepted must not be accepted a second time.
                $step = max(intdiv($factor->lastUsedAt, Totp::PERIOD), intdiv($this->clock->now(), Totp::PERIOD) - 2);
                $this->factors->saveTotp($userId, $this->cipher->seal($secret->toBase32(), $userId), $step);
            }

            return ImportOutcome::App;
        }

        if ($factor->email) {
            if (! $dryRun) {
                $this->factors->replaceRecoveryCodes($userId, $factor->recoveryCodeHashes);
                $this->factors->enableEmail($userId);
            }

            return ImportOutcome::Email;
        }

        return $factor->recoveryCodeHashes === [] ? ImportOutcome::UnknownMethod : ImportOutcome::BackupCodesOnly;
    }
}
