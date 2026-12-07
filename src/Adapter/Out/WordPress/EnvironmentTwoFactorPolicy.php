<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Exception\InvalidThrottlePolicyException;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;

/**
 * Reads the second factor policy from constants or the environment.
 *
 * Off unless `PORTCULLIS_2FA` says otherwise. Setting it to false again is the
 * way back in for a site nobody can pass the second step of.
 *
 * `PORTCULLIS_2FA_REQUIRE_ROLES` lists role slugs separated by commas;
 * `PORTCULLIS_2FA_GRACE_DAYS` the days their accounts have to comply.
 */
final class EnvironmentTwoFactorPolicy implements TwoFactorPolicyPort
{
    public const string ENABLED = 'PORTCULLIS_2FA';

    public const string REQUIRED_ROLES = 'PORTCULLIS_2FA_REQUIRE_ROLES';

    public const string GRACE_DAYS = 'PORTCULLIS_2FA_GRACE_DAYS';

    public function __construct(private readonly EnvironmentReader $reader = new EnvironmentReader) {}

    public function policy(): TwoFactorPolicy
    {
        return new TwoFactorPolicy(
            $this->reader->bool(self::ENABLED, false),
            array_values(array_filter(array_map(trim(...), explode(',', $this->reader->string(self::REQUIRED_ROLES) ?? '')), static fn (string $role): bool => $role !== '')),
            $this->graceDays(),
        );
    }

    private function graceDays(): int
    {
        try {
            return max(0, $this->reader->int(self::GRACE_DAYS, TwoFactorPolicy::DEFAULT_GRACE_DAYS));
        } catch (InvalidThrottlePolicyException $invalidThrottlePolicyException) {
            error_log('[portcullis] '.$invalidThrottlePolicyException->getMessage());

            return TwoFactorPolicy::DEFAULT_GRACE_DAYS;
        }
    }
}
