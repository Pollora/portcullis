<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use WP_Session_Tokens;

/**
 * Remembers, in the session token itself, that a session was opened after the
 * second factor: who signs in again from such a session owes nothing more,
 * whereas a session opened with the password alone proves nothing.
 */
final class SecondFactorSession
{
    /**
     * Key added to the session information WordPress stores with the token.
     */
    public const string KEY = 'portcullis_second_factor';

    /**
     * Marks the sessions this request opens for the account.
     */
    public static function vouchFor(int $userId, HookRegistrarPort $hooks): void
    {
        $hooks->addFilter('attach_session_information', static fn (mixed $session, mixed $owner = 0): mixed => $owner === $userId && is_array($session)
            ? [self::KEY => true] + $session
            : $session, 10, 2);
    }

    /**
     * Whether the session this request carries was opened after the second factor.
     */
    public static function isVouchedFor(int $userId): bool
    {
        $session = WP_Session_Tokens::get_instance($userId)->get(wp_get_session_token());

        return is_array($session) && ($session[self::KEY] ?? null) === true;
    }
}
