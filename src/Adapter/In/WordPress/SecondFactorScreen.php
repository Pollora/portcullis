<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\PendingLogin;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
use RuntimeException;
use WP_Error;
use WP_User;

/**
 * Asks for the code, on the login screen, and grants the session once it is right.
 *
 * Served by `wp-login.php` — from the secret URL when one is configured — so it
 * takes the look of the login screen, including whatever a theme did to it.
 */
final class SecondFactorScreen
{
    public function __construct(
        private readonly PendingLogins $pending,
        private readonly VerifySecondFactor $verify,
        private readonly LoginStepPort $step,
        private readonly SecondFactorForm $form,
        private readonly HookRegistrarPort $hooks,
    ) {}

    public function register(): void
    {
        $this->hooks->addAction('login_form_'.SecondFactorLoginGate::ACTION, [$this, 'show'], 10, 0);
    }

    /**
     * @internal Hooked on `login_form_portcullis_2fa`.
     */
    public function show(): void
    {
        $token = $this->step->token();
        $login = $token === null ? null : $this->pending->find($token);
        $user = $login instanceof PendingLogin ? get_user_by('id', $login->userId) : false;

        if ($token === null || ! $login instanceof PendingLogin || ! $user instanceof WP_User
            || ! hash_equals($login->passwordFingerprint, SecondFactorLoginGate::fingerprint($user))
        ) {
            $this->restart();
        }

        $errors = new WP_Error;
        $readable = $this->verify->canReadAuthenticator($user->ID);
        $recovery = ! $readable || (is_string($_GET['mode'] ?? null) && $_GET['mode'] === 'recovery');

        if (! $readable) {
            $errors->add('portcullis_unreadable', __('The codes of your authenticator app cannot be checked on this site. Use a recovery code, or ask an administrator to reset your second factor.', 'portcullis'));
        }

        $proof = hash_hmac('sha256', 'second-factor', $token);

        if ($this->submitted($proof)) {
            $this->check($user, $login, $token, $errors);
        }

        $this->draw($errors, $proof, $recovery, $login);
    }

    private function submitted(string $proof): bool
    {
        $sent = $_POST['portcullis_proof'] ?? null;

        return is_string($sent) && hash_equals($proof, $sent);
    }

    /**
     * Grants the session on a right code, and says why not otherwise.
     */
    private function check(WP_User $user, PendingLogin $login, string $token, WP_Error $errors): void
    {
        $code = $_POST['portcullis_code'] ?? null;

        try {
            $outcome = $this->verify->verify($user->ID, is_string($code) ? trim(wp_unslash($code)) : '');
        } catch (MissingEncryptionKeyException|UndecryptableSecretException) {
            return;
        } catch (RuntimeException $runtimeException) {
            error_log('[portcullis] second factor not checked: '.$runtimeException->getMessage());
            $errors->add('portcullis_unavailable', __('The code could not be checked. Please try again.', 'portcullis'));

            return;
        }

        if ($outcome === SecondFactorOutcome::Passed) {
            $this->grant($user, $login, $token);
        }

        if ($outcome === SecondFactorOutcome::LockedOut) {
            status_header(429);
            $errors->add('portcullis_locked_out', __('Too many wrong codes. Wait 15 minutes before trying again.', 'portcullis'));

            return;
        }

        $errors->add('portcullis_rejected', __('That code is not valid. Check that the clock of your phone is right, then type the code currently shown.', 'portcullis'));
    }

    private function grant(WP_User $user, PendingLogin $login, string $token): never
    {
        // A second request racing on the same sign-on gets nothing.
        if (! $this->pending->close($token)) {
            $this->restart();
        }

        $this->step->takeTokenBack();
        wp_set_auth_cookie($user->ID, $login->remember);
        wp_set_current_user($user->ID);
        $this->hooks->doAction('wp_login', $user->user_login, $user);

        if ($login->interim) {
            $this->closeOverlay();
        }

        $this->step->redirect($this->destination($user, $login->redirectTo));
    }

    /**
     * Same choice as `wp-login.php` after a password sign-on.
     */
    private function destination(WP_User $user, string $requested): string
    {
        $target = wp_validate_redirect($requested, admin_url());
        $filtered = $this->hooks->applyFilters('login_redirect', $target, $requested, $user);
        $target = is_string($filtered) && $filtered !== '' ? $filtered : admin_url();

        if (($target === 'wp-admin/' || $target === admin_url()) && ! user_can($user, 'edit_posts')) {
            return user_can($user, 'read') ? admin_url('profile.php') : home_url();
        }

        return $target;
    }

    /**
     * Tells the session-expired overlay of the editor that it can close.
     */
    private function closeOverlay(): never
    {
        $GLOBALS['interim_login'] = 'success';

        login_header('', '<p class="message">'.esc_html__('You have logged in successfully.', 'portcullis').'</p>');
        echo '</div></body></html>';

        $this->step->stop();
    }

    private function draw(WP_Error $errors, string $proof, bool $recovery, PendingLogin $login): never
    {
        $url = site_url('wp-login.php?action='.SecondFactorLoginGate::ACTION, 'login_post');
        $GLOBALS['interim_login'] = $login->interim;

        login_header(__('Two-factor authentication', 'portcullis'), '', $errors);

        echo $this->form->render(
            $recovery ? $url.'&mode=recovery' : $url,
            $recovery ? $url : $url.'&mode=recovery',
            wp_login_url(),
            $proof,
            $recovery,
            wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
        );

        login_footer('portcullis_code');

        $this->step->stop();
    }

    private function restart(): never
    {
        $this->step->takeTokenBack();
        $this->step->redirect(wp_login_url());
    }
}
