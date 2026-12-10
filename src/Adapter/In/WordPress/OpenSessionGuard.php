<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Domain\Model\LoginStep;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use WP_Session_Tokens;
use WP_User;

/**
 * Ends the sessions of an account that must now set a second factor up and no
 * longer may put it off.
 *
 * The gate asks for the second factor when someone signs in; a session opened
 * before the account had to have one, or put off during its grace period, would
 * otherwise last as long as its cookie. On every request carrying a session
 * cookie, the account is checked again:
 *
 * - `auth_cookie_valid`: core accepted a session cookie, remember for which account;
 * - `determine_current_user`, after core's own validators: if that account owes
 *   a setup it can no longer put off, its sessions are destroyed and the request
 *   goes on signed out. Signing in again leads to the setup.
 *
 * Only a session cookie is checked: application passwords, WP-CLI and cron do not
 * go through `auth_cookie_valid`, and the gate leaves them alone as well.
 */
final class OpenSessionGuard
{
    /**
     * Account whose session cookie was accepted in this request, 0 when none was.
     */
    private int $cookieUser = 0;

    public function __construct(
        private readonly SecondFactorRequirement $requirement,
        private readonly HookRegistrarPort $hooks,
    ) {}

    public function register(): void
    {
        $this->hooks->addAction('auth_cookie_valid', [$this, 'noteCookie'], 10, 2);
        // After core's cookie (10) and application password (20) validators.
        $this->hooks->addFilter('determine_current_user', [$this, 'endOverdueSession'], 30, 1);
    }

    /**
     * @internal Hooked on `auth_cookie_valid`.
     *
     * @param  mixed  $cookie  Parts of the cookie.
     * @param  mixed  $user  Account the cookie belongs to.
     */
    public function noteCookie(mixed $cookie, mixed $user = null): void
    {
        $this->cookieUser = $user instanceof WP_User ? $user->ID : 0;
    }

    /**
     * Nothing here may ask who the current user is: that is the question being
     * answered, and asking it again would come back to this filter.
     *
     * @internal Hooked on `determine_current_user`.
     *
     * @param  mixed  $userId  Account found so far.
     */
    public function endOverdueSession(mixed $userId): mixed
    {
        if (! is_int($userId) || $userId === 0 || $userId !== $this->cookieUser) {
            return $userId;
        }

        $user = get_userdata($userId);

        // The Two Factor plugin asks its own code, and the gate lets it.
        if (! $user instanceof WP_User || Account::protectedElsewhere($user)) {
            return $userId;
        }

        if ($this->requirement->atSignOn($userId, Account::roles($user)) !== LoginStep::Enrolment) {
            return $userId;
        }

        WP_Session_Tokens::get_instance($userId)->destroy_all();

        return 0;
    }
}
