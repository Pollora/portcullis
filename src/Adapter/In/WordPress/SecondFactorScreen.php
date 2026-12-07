<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Application\Service\EnrolAuthenticator;
use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\LoginStep;
use Pollora\Portcullis\Domain\Model\OtpauthUri;
use Pollora\Portcullis\Domain\Model\PendingLogin;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
use RuntimeException;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

/**
 * The second step of a sign-on: asks for the code, or sets a second factor up
 * for an account that must have one, then lets the session open.
 *
 * Served by `wp-login.php` — from the secret URL when one is configured.
 */
final class SecondFactorScreen
{
    public function __construct(
        private readonly PendingLogins $pending,
        private readonly SecondFactorRequirement $requirement,
        private readonly VerifySecondFactor $verify,
        private readonly EnrolAuthenticator $enrol,
        private readonly LoginStepPort $step,
        private readonly SecondFactorForm $form,
        private readonly EnrolmentForms $enrolment,
        private readonly SessionGrant $session,
        private readonly LoginPage $page,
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
            || ! hash_equals($login->passwordFingerprint, Account::fingerprint($user))
        ) {
            $this->session->restart();
        }

        $proof = hash_hmac('sha256', 'second-factor', $token);
        $hidden = '<input type="hidden" name="portcullis_proof" value="'.esc_attr($proof).'">';
        $sent = $this->submitted($proof);
        $asked = $sent && is_string($_POST['portcullis_do'] ?? null) ? $_POST['portcullis_do'] : '';

        if ($login->enrolled) {
            $this->afterEnrolment($user, $login, $token, $hidden, $asked);
        }

        $owed = $this->requirement->atSignOn($user->ID, Account::roles($user));

        match ($owed) {
            LoginStep::None => $this->session->grant($user, $login, $token),
            LoginStep::Code => $this->askForCode($user, $login, $token, $proof, $sent),
            default => $this->enrol($user, $login, $token, $hidden, $asked, $owed === LoginStep::OfferEnrolment),
        };
    }

    private function submitted(string $proof): bool
    {
        $sent = $_POST['portcullis_proof'] ?? null;

        return is_string($sent) && hash_equals($proof, $sent);
    }

    private function afterEnrolment(WP_User $user, PendingLogin $login, string $token, string $hidden, string $asked): never
    {
        if ($asked === 'finish') {
            $this->session->grant($user, $login, $token);
        }

        $this->draw($this->enrolment->done($this->url(), $hidden), new WP_Error, $login);
    }

    private function askForCode(WP_User $user, PendingLogin $login, string $token, string $proof, bool $sent): never
    {
        $errors = new WP_Error;
        $readable = $this->verify->canReadAuthenticator($user->ID);
        $recovery = ! $readable || (is_string($_GET['mode'] ?? null) && $_GET['mode'] === 'recovery');

        if (! $readable) {
            $errors->add('portcullis_unreadable', __('The codes of your authenticator app cannot be checked on this site. Use a recovery code, or ask an administrator to reset your second factor.', 'portcullis'));
        }

        if ($sent) {
            $this->check($user, $login, $token, $errors);
        }

        $url = $this->url();

        $this->draw($this->form->render(
            $recovery ? $url.'&mode=recovery' : $url,
            $recovery ? $url : $url.'&mode=recovery',
            wp_login_url(),
            $proof,
            $recovery,
            $this->siteName(),
        ), $errors, $login);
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
            $this->session->grant($user, $login, $token);
        }

        if ($outcome === SecondFactorOutcome::LockedOut) {
            status_header(429);
            $errors->add('portcullis_locked_out', __('Too many wrong codes. Wait 15 minutes before trying again.', 'portcullis'));

            return;
        }

        $errors->add('portcullis_rejected', __('That code is not valid. Check that the clock of your phone is right, then type the code currently shown.', 'portcullis'));
    }

    private function enrol(WP_User $user, PendingLogin $login, string $token, string $hidden, string $asked, bool $postponable): never
    {
        $errors = new WP_Error;

        if ($asked === 'later' && $postponable) {
            $this->session->grant($user, $login, $token);
        }

        if ($asked === 'confirm') {
            $code = $_POST['portcullis_code'] ?? null;
            $codes = $this->enrol->confirm($user->ID, is_string($code) ? trim(wp_unslash($code)) : '');

            if ($codes !== null) {
                // Sessions opened with the password alone end here.
                WP_Session_Tokens::get_instance($user->ID)->destroy_all();
                $this->pending->markEnrolled($token, $login);
                $this->draw($this->enrolment->codes($this->url(), $hidden, $codes), $errors, $login);
            }

            $errors->add('portcullis_rejected', __('That code is not valid. Check that the clock of your phone is right, then type the code currently shown.', 'portcullis'));
        }

        if ($asked === 'start' || $asked === 'confirm') {
            try {
                $secret = $this->enrol->key($user->ID);
                $this->draw($this->enrolment->scan($this->url(), $hidden, $secret, OtpauthUri::for($secret, $this->siteName(), $user->user_login)), $errors, $login);
            } catch (MissingEncryptionKeyException) {
                $errors->add('portcullis_unavailable', __('Two-factor authentication cannot be set up on this site: its encryption key is missing. Contact an administrator.', 'portcullis'));
            }
        }

        $this->draw($this->enrolment->intro($this->url(), $hidden, $postponable ? $this->requirement->daysLeft($user->ID) : null), $errors, $login);
    }

    private function draw(string $html, WP_Error $errors, PendingLogin $login): never
    {
        $this->page->draw(__('Two-factor authentication', 'portcullis'), $html, $errors, $login->interim);
    }

    private function url(): string
    {
        return site_url('wp-login.php?action='.SecondFactorLoginGate::ACTION, 'login_post');
    }

    private function siteName(): string
    {
        return wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
    }
}
