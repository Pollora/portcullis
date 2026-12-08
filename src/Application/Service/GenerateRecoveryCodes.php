<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\RecoveryCode;
use Pollora\Portcullis\Port\Out\RecoveryCodeHasherPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * Issues a new set of recovery codes, which voids the previous one.
 */
final class GenerateRecoveryCodes
{
    public function __construct(
        private readonly SecondFactorStorePort $store,
        private readonly RecoveryCodeHasherPort $hasher,
    ) {}

    /**
     * @return list<string> The codes, formatted. This is the only time they exist in clear.
     */
    public function generate(int $userId): array
    {
        $codes = [];
        $hashes = [];

        for ($issued = 0; $issued < RecoveryCode::SET_SIZE; $issued++) {
            $code = RecoveryCode::fromRandomBytes(random_bytes(RecoveryCode::LENGTH));
            $codes[] = RecoveryCode::format($code);
            $hashes[] = $this->hasher->hash($code);
        }

        $this->store->replaceRecoveryCodes($userId, $hashes);

        return $codes;
    }
}
