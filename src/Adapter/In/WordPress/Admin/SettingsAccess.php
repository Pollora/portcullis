<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

/**
 * Who may see and change the login settings.
 *
 * The policy is network-wide on a multisite, so only who administers the network
 * may. An application password may not: the settings are changed by a person,
 * from the screen.
 */
final class SettingsAccess
{
    public static function capability(): string
    {
        return is_multisite() ? 'manage_network_options' : 'manage_options';
    }

    public static function allowed(): bool
    {
        if (function_exists('rest_get_authenticated_app_password') && rest_get_authenticated_app_password() !== null) {
            return false;
        }

        return current_user_can(self::capability());
    }
}
