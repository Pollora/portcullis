<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Closure;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\SignInWithoutPassword;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Model\PasskeyClaim;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\PasskeyLoginTokenPort;
use Pollora\Portcullis\Port\Out\PasskeyRelyingPartyPort;
use Pollora\Portcullis\Port\Out\PasswordlessSettingPort;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_User;

/**
 * Signs an account in with a passkey alone, through the `authenticate` filter
 * that `wp-login.php` runs for a password.
 *
 * Going through the filter keeps everything WordPress does after a sign-in:
 * the cookie, "remember me", the redirect, `wp_login`, and what other plugins
 * hook there. A passkey is two factors in one gesture (the key, and the person
 * verified by the authenticator, which the sign-in requires), so no second
 * factor is asked after it, and the session is marked as opened after one.
 *
 * Nothing is read unless the site allows it, the request is the login form's
 * and the browser holds the token of the challenge it was given: an answer made
 * elsewhere and posted from this browser is refused. Every refusal is the same
 * `authentication_failed` error, which the brute-force protection counts and
 * which says nothing about why.
 */
final class PasswordlessLogin
{
    /**
     * Field of the login form that carries the assertion, in JSON.
     */
    public const string FIELD = 'portcullis_passwordless';

    /**
     * @param  Closure(int): void  $proven  Told the account a passkey just signed in.
     */
    public function __construct(
        private readonly SignInWithoutPassword $signIn,
        private readonly VerifySecondFactor $verify,
        private readonly PasskeyRelyingPartyPort $relyingParty,
        private readonly SecondFactorRequirement $requirement,
        private readonly PasskeyLoginTokenPort $token,
        private readonly PasswordlessSettingPort $setting,
        private readonly HookRegistrarPort $hooks,
        private readonly Closure $proven,
    ) {}

    public function register(): void
    {
        // Before core looks at a password (20), after the brute-force guard turned a locked-out attempt away.
        $this->hooks->addFilter('authenticate', [$this, 'authenticate'], 5, 1);
    }

    /**
     * @internal Hooked on `authenticate`.
     *
     * @param  mixed  $user  Result so far: only an attempt nobody has judged is looked at.
     */
    public function authenticate(mixed $user): mixed
    {
        $answer = $_POST[self::FIELD] ?? null;

        if ($user !== null || ! is_string($answer) || $answer === '' || ! $this->mayRead()) {
            return $user;
        }

        $party = $this->offer();
        $token = $this->token->token();

        // One try per challenge, whatever happens next.
        $this->token->forget();

        if (! $party instanceof PasskeyRelyingParty || $token === null) {
            return $this->refused();
        }

        $answer = wp_unslash($answer);

        try {
            $claim = $this->signIn->claim($answer, $token, $party);
            $outcome = $claim instanceof PasskeyClaim
                ? $this->verify->counted($claim->userId, fn (): bool => $this->signIn->prove($claim, $answer, $party))
                : SecondFactorOutcome::Rejected;
        } catch (RuntimeException $runtimeException) {
            error_log('[portcullis] passkey not checked: '.$runtimeException->getMessage());

            return $this->refused();
        }

        // A key the account owns that did not prove the person, or a lock-out: the factor failed, as a wrong code does. Only an
        // account named by one of its own credentials is told; a key nobody knows names no one, so nothing leaks and no stranger's
        // guess can mark an account.
        if ($claim instanceof PasskeyClaim && $outcome !== SecondFactorOutcome::Passed) {
            $this->report('pollora/portcullis/second_factor_failed', $claim->userId, TwoFactorPolicy::PASSKEY);
        }

        $account = $claim instanceof PasskeyClaim && $outcome === SecondFactorOutcome::Passed ? get_userdata($claim->userId) : false;

        if (! $account instanceof WP_User) {
            return $this->refused();
        }

        // Core runs this filter inside its password checks only, which a passkey never reaches: what
        // plugins use it for (pending, banned, unverified accounts) must still be able to refuse.
        $allowed = $this->hooks->applyFilters('wp_authenticate_user', $account, '');

        if (! $allowed instanceof WP_User) {
            return $allowed instanceof WP_Error ? $allowed : $this->refused();
        }

        // Both factors are proven: the second step must not be asked, even if the form also sent a password.
        ($this->proven)($allowed->ID);
        SecondFactorSession::vouchFor($allowed->ID, $this->hooks);

        // Told as a second factor passed, by the method, as when one is asked after a password: what follows the factor
        // (a journal, an alert) sees the passkey sign-in too.
        $this->report('pollora/portcullis/second_factor_passed', $allowed->ID, TwoFactorPolicy::PASSKEY);

        return $allowed;
    }

    /**
     * The domain to ask a passkey for, `null` when this request cannot sign in
     * with one: the site does not allow it, passkeys cannot be checked, or this
     * is not `wp-login.php`.
     *
     * @internal Shared with the button of the login screen.
     */
    public function offer(): ?PasskeyRelyingParty
    {
        return $this->onLoginScreen() && $this->requirement->offersPasskeys() && $this->signIn->isAvailable()
            ? $this->relyingParty->relyingParty()
            : null;
    }

    /**
     * Only the login form (`wp-login.php`, posted to), and only where it can be
     * answered: not by a script of the XML-RPC or REST API, nor by another form
     * that happens to call `wp_authenticate()`.
     */
    private function mayRead(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $this->onLoginScreen();
    }

    private function onLoginScreen(): bool
    {
        return $this->setting->enabled()
            && ($GLOBALS['pagenow'] ?? '') === 'wp-login.php'
            && ! (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)
            && ! (defined('REST_REQUEST') && REST_REQUEST)
            && ! wp_doing_ajax();
    }

    /**
     * A listener that fails must not take the sign-in down with it.
     */
    private function report(string $hook, mixed ...$arguments): void
    {
        try {
            $this->hooks->doAction($hook, ...$arguments);
        } catch (Throwable $throwable) {
            error_log('[portcullis] A listener of '.$hook.' failed: '.$throwable->getMessage());
        }
    }

    private function refused(): WP_Error
    {
        return new WP_Error('authentication_failed', __('<strong>Error:</strong> That passkey could not be verified. Try again, or sign in with your password.', 'portcullis'));
    }
}
