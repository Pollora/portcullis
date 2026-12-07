<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;

/**
 * Tells whether a correct password is enough for an account.
 */
final class SecondFactorRequirement
{
    public function __construct(
        private readonly TwoFactorPolicyPort $policy,
        private readonly SecondFactorStorePort $factors,
    ) {}

    public function appliesTo(int $userId): bool
    {
        return $this->policy->policy()->enabled && $this->factors->totpSecret($userId) !== null;
    }
}
