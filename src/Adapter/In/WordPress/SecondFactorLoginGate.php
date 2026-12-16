<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Domain\Model\LoginStep;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

/**
 * Holds back the session of an account that still owes its second factor, or has
 * to set one up.
 *
 * `wp_signon()` sets the session cookie before it fires `wp_login`, so the gate
 * acts on three moments of the same request:
 *
 * - `authenticate`, last: the password was right, remember for which account;
 * - `send_auth_cookies`: nothing is sent to the browser for that account, and
 *   the session token WordPress created is destroyed;
 * - `wp_login`: a pending sign-on is opened and the browser is sent to the code
 *   screen, before anything else treats the user as signed in.
 *
 * Holding the cookie back rather than only redirecting means that a login form
 * which never fires `wp_login` grants nothing either.
 *
 * XML-RPC, REST and AJAX requests cannot be shown a screen: the password is
 * refused there. Application passwords are not affected — they exist for that.
 * A password reset is held too: WooCommerce signs the account in right after it.
 * Other code calling `wp_set_auth_cookie()` without checking a password, such as
 * a single sign-on plugin, is outside the reach of the gate.
 */
final class SecondFactorLoginGate
{
    /**
     * Action of the login screen that asks for the code.
     */
    public const string ACTION = 'portcullis_2fa';

    public const string ERROR_CODE = 'portcullis_second_factor_required';

    /**
     * Account whose password was accepted in this request, 0 when none is held.
     */
    private int $held = 0;

    private bool $remember = false;

    /**
     * Account an application password authenticated, 0 when none did.
     */
    private int $applicationPassword = 0;

    /**
     * Account a passkey alone authenticated, 0 when none did.
     */
    private int $passkey = 0;

    public function __construct(
        private readonly SecondFactorRequirement $requirement,
        private readonly PendingLogins $pending,
        private readonly LoginStepPort $step,
        private readonly ClockPort $clock,
        private readonly HookRegistrarPort $hooks,
        private readonly TrustedBrowsers $browsers,
    ) {}

    public function register(): void
    {
        $this->hooks->addFilter('authenticate', [$this, 'forgetApplicationPassword'], PHP_INT_MIN, 1);
        $this->hooks->addAction('application_password_did_authenticate', [$this, 'noteApplicationPassword'], 10, 1);
        $this->hooks->addAction('password_reset', [$this, 'holdAfterReset'], 10, 1);
        $this->hooks->addFilter('authenticate', [$this, 'hold'], PHP_INT_MAX, 3);
        $this->hooks->addAction('set_auth_cookie', [$this, 'destroyHeldSession'], 10, 6);
        $this->hooks->addFilter('send_auth_cookies', [$this, 'holdCookies'], PHP_INT_MAX, 4);
        $this->hooks->addAction('wp_login', [$this, 'askForCode'], 2, 2);
    }

    /**
     * @internal Hooked on `application_password_did_authenticate`.
     */
    public function noteApplicationPassword(mixed $user = null): void
    {
        $this->applicationPassword = $user instanceof WP_User ? $user->ID : 0;
    }

    /**
     * A passkey that signed an account in by itself is both factors: whatever
     * password the same form carried, nothing more is owed.
     *
     * @internal Called by {@see PasswordlessLogin}.
     */
    public function notePasskey(int $userId): void
    {
        $this->passkey = $userId;
    }

    /**
     * One request can try several sign-ons, as XML-RPC `system.multicall` does:
     * what an application password or a passkey proved for one says nothing of
     * the next.
     *
     * @internal Hooked on `authenticate` first.
     */
    public function forgetApplicationPassword(mixed $user): mixed
    {
        $this->applicationPassword = 0;
        $this->passkey = 0;

        return $user;
    }

    /**
     * A reset proves access to the mailbox, not the second factor.
     *
     * @internal Hooked on `password_reset`.
     */
    public function holdAfterReset(mixed $user): void
    {
        if ($user instanceof WP_User && $this->stepOwedBy($user) !== LoginStep::None) {
            $this->held = $user->ID;
        }
    }

    /**
     * @internal Hooked on `authenticate` last.
     *
     * @param  mixed  $user  Final result of the chain.
     * @param  mixed  $username  Submitted login.
     * @param  mixed  $password  Submitted password.
     */
    public function hold(mixed $user, mixed $username, mixed $password): mixed
    {
        // Without a password, core is re-reading an existing session.
        if (! $user instanceof WP_User || ! is_string($password) || $password === '' || $this->applicationPassword === $user->ID || $this->passkey === $user->ID) {
            return $user;
        }

        // The object still carries the hash as it was before this sign-on, which
        // WordPress may have rewritten while checking the password.
        $stored = get_userdata($user->ID);
        $fingerprint = Account::fingerprint($stored instanceof WP_User ? $stored : $user);
        $this->browsers->follow($user->ID, Account::fingerprint($user), $fingerprint);

        $step = $this->stepOwedBy($user);

        if ($step === LoginStep::None) {
            return $user;
        }

        if ($this->cannotShowAScreen()) {
            // While it can still be put off, a script keeps signing in.
            return $step->blocksPasswordAlone()
                ? new WP_Error(self::ERROR_CODE, __('<strong>Error:</strong> This account is protected by two-factor authentication. Sign in from the login screen, or use an application password.', 'portcullis'))
                : $user;
        }

        // Only a code is spared, never a setup.
        if ($step === LoginStep::Code && $this->browsers->trusts($user->ID, $this->step->trustedToken($user->ID), $fingerprint)) {
            SecondFactorSession::vouchFor($user->ID, $this->hooks);

            return $user;
        }

        $this->held = $user->ID;

        return $user;
    }

    /**
     * @internal Hooked on `set_auth_cookie`.
     */
    public function destroyHeldSession(mixed $cookie, mixed $expire, mixed $expiration, mixed $userId, mixed $scheme, mixed $token): void
    {
        if (! $this->isHeld($userId) || ! is_string($token)) {
            return;
        }

        // A cookie that lasts beyond the browser session means "Remember Me".
        $this->remember = (bool) $expire;

        WP_Session_Tokens::get_instance($this->held)->destroy($token);
    }

    /**
     * @internal Hooked on `send_auth_cookies` last.
     */
    public function holdCookies(mixed $send, mixed $expire = 0, mixed $expiration = 0, mixed $userId = 0): mixed
    {
        return $this->isHeld($userId) ? false : $send;
    }

    /**
     * @internal Hooked on `wp_login` right after the brute-force counters are cleared.
     */
    public function askForCode(mixed $userLogin, mixed $user = null): void
    {
        if (! $user instanceof WP_User || ! $this->isHeld($user->ID)) {
            return;
        }

        // Read again: WordPress may have rehashed the password during this very
        // sign-on, and the object it hands over still carries the old hash.
        $stored = get_userdata($user->ID);

        $token = $this->pending->open(
            $user->ID,
            $this->remember,
            $this->requestedRedirect(),
            isset($_REQUEST['interim-login']),
            Account::fingerprint($stored instanceof WP_User ? $stored : $user),
        );

        $this->step->giveToken($token, $this->clock->now() + PendingLogins::LIFETIME);
        $this->step->redirect(site_url('wp-login.php?action='.self::ACTION, 'login'));
    }

    /**
     * Nothing is owed by who signs in from a session opened after the second
     * factor, or by who another plugin protects. A session opened with the
     * password alone proves nothing more than the password does.
     */
    private function stepOwedBy(WP_User $user): LoginStep
    {
        return (get_current_user_id() === $user->ID && SecondFactorSession::isVouchedFor($user->ID)) || Account::protectedElsewhere($user)
            ? LoginStep::None
            : $this->requirement->atSignOn($user->ID, Account::roles($user));
    }

    private function isHeld(mixed $userId): bool
    {
        return $this->held !== 0 && $userId === $this->held;
    }

    /**
     * Where the form asked to go, or the page it was on.
     */
    private function requestedRedirect(): string
    {
        // `redirect` is the field of front-end forms, WooCommerce's among them.
        foreach (['redirect_to', 'redirect'] as $field) {
            $requested = $_REQUEST[$field] ?? null;

            if (is_string($requested) && $requested !== '') {
                return wp_unslash($requested);
            }
        }

        // Not wp_get_referer(): it answers false for a form that posts to its own page.
        $referer = wp_get_raw_referer();

        if (! is_string($referer) || str_contains($referer, 'wp-login.php')) {
            return '';
        }

        // The login screen itself, under its secret address, is not a destination.
        return $this->path($referer) === $this->path(wp_login_url()) ? '' : $referer;
    }

    private function path(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) ? rtrim($path, '/') : '';
    }

    private function cannotShowAScreen(): bool
    {
        return (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)
            || (defined('REST_REQUEST') && REST_REQUEST)
            || wp_doing_ajax();
    }
}
