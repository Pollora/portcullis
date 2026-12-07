<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * What the installation asks of its accounts regarding a second factor.
 */
final readonly class TwoFactorPolicy
{
    public const int DEFAULT_GRACE_DAYS = 14;

    /**
     * @param  bool  $enabled  Whether second factors are offered and asked for at all.
     * @param  list<string>  $requiredRoles  Roles whose accounts must set one up.
     * @param  int  $graceDays  Days an account may still sign in without one, from its first sign-in asked for it.
     */
    public function __construct(
        public bool $enabled = false,
        public array $requiredRoles = [],
        public int $graceDays = self::DEFAULT_GRACE_DAYS,
    ) {}

    /**
     * @param  list<string>  $roles  Roles of an account.
     */
    public function requires(array $roles): bool
    {
        return $this->enabled && array_intersect($roles, $this->requiredRoles) !== [];
    }

    /**
     * When an account whose grace started then must have set its second factor up.
     */
    public function deadline(int $graceStartedAt): int
    {
        return $graceStartedAt + max(0, $this->graceDays) * 86400;
    }
}
