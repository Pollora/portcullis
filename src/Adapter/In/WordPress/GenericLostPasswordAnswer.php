<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
use WP_Error;

/**
 * Answers "lost password" for an account that does not exist as for one that does.
 *
 * WordPress shows "there is no account with that username or email address" for
 * the first and sends the second to "check your email", which makes the form an
 * oracle for valid accounts. Removing the error is not enough: for a login, core
 * adds it after its last filter. So the request is answered from inside that
 * filter, with the redirect core gives a known account.
 *
 * Only the login screen is answered for. Other callers of `retrieve_password()`
 * keep the value it returns.
 */
final class GenericLostPasswordAnswer
{
    /**
     * Codes core has already set for an unknown account. An error from anything
     * else, a captcha for one, is shown as usual: it does not depend on the account.
     *
     * @var list<string>
     */
    private const array DISCLOSING_CODES = ['invalid_email'];

    /**
     * @param  LoginStepPort  $step  Sends the browser elsewhere and stops.
     * @param  HookRegistrarPort  $hooks  Hook system of the host.
     */
    public function __construct(
        private readonly LoginStepPort $step,
        private readonly HookRegistrarPort $hooks,
    ) {}

    /**
     * Registers the filter.
     */
    public function register(): void
    {
        $this->hooks->addFilter('lostpassword_errors', [$this, 'answer'], PHP_INT_MAX, 2);
    }

    /**
     * Ends the request of an unknown account the way a known one ends.
     *
     * @internal Hooked on `lostpassword_errors`; not part of the public API.
     *
     * @param  mixed  $errors  Errors found so far, a WP_Error unless a plugin misbehaves.
     * @param  mixed  $account  The account asked for, false when there is none.
     */
    public function answer(mixed $errors, mixed $account): mixed
    {
        if ($account !== false || ! $errors instanceof WP_Error || did_action('login_init') === 0) {
            return $errors;
        }

        if (array_diff($errors->get_error_codes(), self::DISCLOSING_CODES) !== []) {
            return $errors;
        }

        // The destination core uses for a known account, in `wp-login.php`.
        $asked = $_REQUEST['redirect_to'] ?? null;

        $this->step->redirect(is_string($asked) && $asked !== '' ? $asked : 'wp-login.php?checkemail=confirm');
    }
}
