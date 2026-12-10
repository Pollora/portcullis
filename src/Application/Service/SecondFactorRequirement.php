<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\LoginStep;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;

/**
 * Tells what a correct password is still not enough for.
 */
final class SecondFactorRequirement
{
    public function __construct(
        private readonly TwoFactorPolicyPort $policy,
        private readonly SecondFactorStorePort $factors,
        private readonly ClockPort $clock,
    ) {}

    /**
     * What this sign-on owes. The first time an account is asked to set a second
     * factor up, its grace period starts.
     *
     * @param  list<string>  $roles  Roles of the account.
     */
    public function atSignOn(int $userId, array $roles): LoginStep
    {
        $policy = $this->policy->policy();

        if (! $policy->enabled) {
            return LoginStep::None;
        }

        if ($this->factors->hasSecondFactor($userId)) {
            return LoginStep::Code;
        }

        if (! $policy->requires($roles)) {
            return LoginStep::None;
        }

        $started = $this->factors->graceStartedAt($userId);

        if ($started === null) {
            $started = $this->clock->now();
            $this->factors->startGrace($userId, $started);
        }

        return $policy->deadline($started) > $this->clock->now() ? LoginStep::OfferEnrolment : LoginStep::Enrolment;
    }

    /**
     * Whole days left to set a second factor up, at least 1 while it can still be put off.
     */
    public function daysLeft(int $userId): int
    {
        $started = $this->factors->graceStartedAt($userId) ?? $this->clock->now();

        return max(0, (int) ceil(($this->policy->policy()->deadline($started) - $this->clock->now()) / 86400));
    }

    /**
     * Whether an account may choose to receive its codes by email.
     */
    public function offersEmail(): bool
    {
        $policy = $this->policy->policy();

        return $policy->enabled && $policy->emailCode;
    }

    /**
     * Whether accounts may add passkeys.
     */
    public function offersPasskeys(): bool
    {
        $policy = $this->policy->policy();

        return $policy->enabled && $policy->passkeys;
    }

    /**
     * Whether the account may not go without a second factor.
     *
     * @param  list<string>  $roles  Roles of the account.
     */
    public function isRequiredFor(array $roles): bool
    {
        return $this->policy->policy()->requires($roles);
    }
}
