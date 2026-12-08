<?php

declare(strict_types=1);

namespace Pollora\Portcullis;

use Pollora\Portcullis\Adapter\In\WordPress\Account;
use Pollora\Portcullis\Adapter\In\WordPress\SecurityScreen;
use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;
use WP_User;

/**
 * What other code may ask about the second factor, without changing anything.
 */
final class TwoFactor
{
    private static ?TwoFactorPolicyPort $policy = null;

    /**
     * @internal Called by {@see Portcullis::boot()}.
     */
    public static function answerFrom(TwoFactorPolicyPort $policy): void
    {
        self::$policy = $policy;
    }

    /**
     * Whether this site asks for a second factor. False when the package is not booted.
     */
    public static function isEnabled(): bool
    {
        return self::$policy?->policy()->enabled === true;
    }

    /**
     * Whether the account has set a second factor up with this package.
     */
    public static function isEnrolled(int $userId): bool
    {
        return (new UserMetaSecondFactorStore)->hasSecondFactor($userId);
    }

    /**
     * Roles whose accounts must set a second factor up, none while it is off.
     *
     * @return list<string>
     */
    public static function requiredRoles(): array
    {
        $policy = self::$policy?->policy();

        return $policy?->enabled === true ? $policy->requiredRoles : [];
    }

    /**
     * Whether the policy forbids the account to go without a second factor.
     */
    public static function isRequiredFor(int $userId): bool
    {
        $user = get_userdata($userId);

        return $user instanceof WP_User && self::$policy?->policy()->requires(Account::roles($user)) === true;
    }

    /**
     * Where a signed-in account sets its second factor up. The screen exists
     * only while {@see self::isEnabled()}.
     */
    public static function setupUrl(): string
    {
        return SecurityScreen::url();
    }
}
