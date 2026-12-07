<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use WP_User;

/**
 * What the second factor needs to know about a WordPress account.
 */
final class Account
{
    /**
     * Roles the policy is matched against. A super administrator may hold none
     * on the current site, and is an administrator all the same.
     *
     * @return list<string>
     */
    public static function roles(WP_User $user): array
    {
        $roles = array_values(array_filter((array) $user->roles, is_string(...)));

        if (is_multisite() && is_super_admin($user->ID)) {
            $roles[] = 'administrator';
        }

        return $roles;
    }

    /**
     * Changes whenever the password of the account does.
     */
    public static function fingerprint(WP_User $user): string
    {
        return hash('sha256', self::passwordHash($user));
    }

    public static function passwordHash(WP_User $user): string
    {
        $hash = $user->get('user_pass');

        return is_string($hash) ? $hash : '';
    }

    /**
     * The Two Factor plugin already asks its own code: asking twice helps nobody.
     */
    public static function protectedElsewhere(WP_User $user): bool
    {
        $check = ['Two_Factor_Core', 'is_user_using_two_factor'];

        return is_callable($check) && (bool) $check($user->ID);
    }
}
