<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Application\Service\AccountFactors;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\EnrolAuthenticator;
use Pollora\Portcullis\Application\Service\EnrolEmail;
use Pollora\Portcullis\Application\Service\EnrolFirstPasskey;
use Pollora\Portcullis\Application\Service\EnrolMethod;
use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\SignInWithPasskey;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\LoginStep;
use Pollora\Portcullis\Domain\Model\OtpauthUri;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\PendingLogin;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
use Pollora\Portcullis\Port\Out\PasskeyRelyingPartyPort;
use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use RuntimeException;
use Throwable;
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
        private readonly SecondFactorStorePort $factors,
        private readonly EmailCodes $emails,
        private readonly EnrolEmail $enrolEmail,
        private readonly TrustedBrowsers $browsers,
        private readonly SecondFactorMethodsPort $methods,
        private readonly EnrolMethod $enrolMethod,
        private readonly ?SignInWithPasskey $passkeys = null,
        private readonly ?PasskeyRelyingPartyPort $relyingParty = null,
        private readonly ?AccountFactors $standing = null,
        private readonly ?EnrolFirstPasskey $firstPasskey = null,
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
            LoginStep::Code => $this->askForCode($user, $login, $token, $proof, $sent, $asked),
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
            $this->session->grant($user, $login, $token, secondFactor: true);
        }

        $this->draw($this->enrolment->done($this->url(), $hidden), new WP_Error, $login);
    }

    private function askForCode(WP_User $user, PendingLogin $login, string $token, string $proof, bool $sent, string $asked): never
    {
        $errors = new WP_Error;
        $byEmail = $this->factors->usesEmail($user->ID);
        $added = $this->factors->method($user->ID);
        $method = $added === null ? null : $this->methods->find($added);
        // Passkeys alone: the field takes recovery codes only, and the passkeys are offered all the same.
        $passkeyOnly = $this->standing?->isPasskeyOnly($user->ID) === true;
        $readable = $added === null ? $byEmail || $this->verify->canReadAuthenticator($user->ID) : $method instanceof SecondFactorMethod;
        $recovery = ! $readable || (is_string($_GET['mode'] ?? null) && $_GET['mode'] === 'recovery');

        $passkeys = $this->passkeys;
        $party = $passkeys instanceof SignInWithPasskey ? $this->passkeyParty($passkeys) : null;

        if ($passkeyOnly) {
            if (! $party instanceof PasskeyRelyingParty || $this->standing?->hasUsablePasskey($user->ID, $party) !== true) {
                $errors->add('portcullis_unreadable', __('Your passkeys cannot be used on this site at the moment. Use a recovery code, or ask an administrator to reset your second factor.', 'portcullis'));
            }
        } elseif (! $readable) {
            $errors->add('portcullis_unreadable', $added === null
                ? __('The codes of your authenticator app cannot be checked on this site. Use a recovery code, or ask an administrator to reset your second factor.', 'portcullis')
                : __('Your second factor is not available on this site at the moment. Use a recovery code, or ask an administrator to reset your second factor.', 'portcullis'));
        }

        // Not after a recovery code, a sign of a lost phone, nor in the overlay. A passkey alone may trust the browser.
        $trustDays = ($recovery && ! $passkeyOnly) || $login->interim ? 0 : $this->browsers->daysFor($user->ID);

        if ($sent && $asked === 'passkey') {
            // Never read as a code: one answer, one attempt counted.
            if ($passkeys instanceof SignInWithPasskey && $party instanceof PasskeyRelyingParty) {
                $this->checkPasskey($user, $login, $token, $errors, $passkeys, $party, $trustDays > 0);
            }
        } elseif ($sent && $asked !== 'resend') {
            // In an account of passkeys alone, what is typed is a recovery code: never a reason to trust the browser.
            $this->check($user, $login, $token, $errors, $byEmail, $added !== null, $trustDays > 0 && ! $passkeyOnly);
        }

        // After the check: a code that just expired is replaced on the same screen.
        if ($byEmail && ! $recovery && ! $this->verify->isLockedOut($user->ID)) {
            EmailCodeSending::report($this->emails->send($user->ID, $asked === 'resend'), $asked === 'resend', $errors);
        }

        $url = $this->url();
        $switch = $recovery ? $url : $url.'&mode=recovery';
        $prompt = null;

        if ($method instanceof SecondFactorMethod && ! $recovery && ! $this->verify->isLockedOut($user->ID)) {
            $prompt = $method->prompt($user->ID, $asked === 'resend');
        }

        $passkey = '';

        // Not in the overlay of an expired session, nor once wrong answers put the account on hold. An account of passkeys
        // alone is offered them everywhere: otherwise each expired session would spend a recovery code.
        if ($passkeys instanceof SignInWithPasskey && $party instanceof PasskeyRelyingParty && ($passkeyOnly || (! $recovery && ! $login->interim)) && ! $this->onHold($user->ID)) {
            $options = $passkeys->options($user->ID, $token, $party);
            $passkey = $options === null ? '' : $this->form->passkey($url, $proof, $options, $passkeyOnly);
        }

        $this->draw($this->form->render(
            $recovery ? $url.'&mode=recovery' : $url,
            // Nowhere to go back to when only a recovery code can be checked.
            $readable ? $switch : null,
            wp_login_url(),
            $proof,
            $recovery,
            $this->siteName(),
            $byEmail ? EmailCodeSending::masked($user->user_email) : null,
            $trustDays,
            $method?->label(),
            $prompt ?? '',
            $method?->canResend() === true,
            $passkey,
            $passkeyOnly,
        ), $errors, $login);
    }

    /**
     * Whether wrong answers put the account on hold; taken as so when the
     * attempts cannot be read, rather than issuing a challenge for nothing.
     */
    private function onHold(int $userId): bool
    {
        try {
            return $this->verify->isLockedOut($userId);
        } catch (RuntimeException) {
            return true;
        }
    }

    /**
     * Where passkeys are offered: the site allows them, the library is there,
     * and browsers accept this address.
     */
    private function passkeyParty(SignInWithPasskey $passkeys): ?PasskeyRelyingParty
    {
        if (! $this->requirement->offersPasskeys() || ! $passkeys->isAvailable()) {
            return null;
        }

        return $this->relyingParty?->relyingParty();
    }

    /**
     * Grants the session on a passkey of the account, and says why not otherwise.
     */
    private function checkPasskey(WP_User $user, PendingLogin $login, string $token, WP_Error $errors, SignInWithPasskey $passkeys, PasskeyRelyingParty $party, bool $mayTrust): void
    {
        $answer = $_POST['portcullis_passkey'] ?? null;
        $answer = is_string($answer) ? wp_unslash($answer) : '';

        try {
            $outcome = $this->verify->counted($user->ID, static fn (): bool => $passkeys->confirm($user->ID, $answer, $token, $party));
        } catch (RuntimeException $runtimeException) {
            error_log('[portcullis] passkey not checked: '.$runtimeException->getMessage());
            $errors->add('portcullis_unavailable', __('The passkey could not be checked. Please try again.', 'portcullis'));

            return;
        }

        if ($outcome === SecondFactorOutcome::Passed) {
            $this->report('pollora/portcullis/second_factor_passed', $user->ID, TwoFactorPolicy::PASSKEY);

            if ($mayTrust && isset($_POST['portcullis_trust'])) {
                $this->trustBrowser($user);
            }

            $this->session->grant($user, $login, $token, secondFactor: true);
        }

        $this->report('pollora/portcullis/second_factor_failed', $user->ID);

        if ($outcome === SecondFactorOutcome::LockedOut) {
            status_header(429);
            $errors->add('portcullis_locked_out', __('Too many wrong codes. Wait 15 minutes before trying again.', 'portcullis'));

            return;
        }

        $errors->add('portcullis_passkey_rejected', __('That passkey could not be verified. Try again, or type a code.', 'portcullis'));
    }

    /**
     * Grants the session on a right code, and says why not otherwise.
     */
    private function check(WP_User $user, PendingLogin $login, string $token, WP_Error $errors, bool $byEmail, bool $added, bool $mayTrust): void
    {
        $code = $_POST['portcullis_code'] ?? null;
        $recoveryCodes = count($this->factors->recoveryCodeHashes($user->ID));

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
            $this->report('pollora/portcullis/second_factor_passed', $user->ID, match (true) {
                count($this->factors->recoveryCodeHashes($user->ID)) < $recoveryCodes => 'recovery_code',
                $added => (string) $this->factors->method($user->ID),
                $byEmail => 'email',
                default => 'totp',
            });

            if ($mayTrust && isset($_POST['portcullis_trust'])) {
                $this->trustBrowser($user);
            }

            $this->session->grant($user, $login, $token, secondFactor: true);
        }

        $this->report('pollora/portcullis/second_factor_failed', $user->ID);

        if ($outcome === SecondFactorOutcome::LockedOut) {
            status_header(429);
            $errors->add('portcullis_locked_out', __('Too many wrong codes. Wait 15 minutes before trying again.', 'portcullis'));

            return;
        }

        $errors->add('portcullis_rejected', match (true) {
            $added => __('That code is not valid.', 'portcullis'),
            $byEmail => __('That code is not valid. Type the one in the latest email.', 'portcullis'),
            default => __('That code is not valid. Check that the clock of your phone is right, then type the code currently shown.', 'portcullis'),
        });
    }

    /**
     * Tells whoever listens. What a listener does, failing included, changes
     * nothing to the sign-on.
     */
    private function report(string $hook, mixed ...$arguments): void
    {
        try {
            $this->hooks->doAction($hook, ...$arguments);
        } catch (Throwable $throwable) {
            error_log('[portcullis] A listener of '.$hook.' failed: '.$throwable->getMessage());
        }
    }

    private function trustBrowser(WP_User $user): void
    {
        $trust = $this->browsers->trust($user->ID, Account::fingerprint($user));

        if ($trust !== null) {
            $this->step->giveTrustedToken($user->ID, ...$trust);
        }
    }

    private function enrol(WP_User $user, PendingLogin $login, string $token, string $hidden, string $asked, bool $postponable): never
    {
        $errors = new WP_Error;

        if ($asked === 'later' && $postponable) {
            $this->session->grant($user, $login, $token);
        }

        if (str_starts_with($asked, 'email') && $this->requirement->offersEmail()) {
            $this->enrolByEmail($user, $login, $token, $hidden, $asked);
        }

        $offered = $this->enrolMethod->offeredTo($user->ID);
        [$step, $id] = explode(':', $asked, 2) + [1 => ''];

        if (str_starts_with($step, 'method') && isset($offered[$id])) {
            $this->enrolWithMethod($user, $login, $token, $hidden, $step, $offered[$id]);
        }

        $party = $this->firstPasskeyParty();

        if ($party instanceof PasskeyRelyingParty && in_array($asked, ['passkey_start', 'passkey_confirm'], true)) {
            $this->enrolWithPasskey($user, $login, $token, $hidden, $asked, $party);
        }

        if ($asked === 'confirm') {
            $code = $_POST['portcullis_code'] ?? null;
            $codes = $this->enrol->confirm($user->ID, is_string($code) ? trim(wp_unslash($code)) : '', $token);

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
                $secret = $this->enrol->key($user->ID, $token);
                $this->draw($this->enrolment->scan($this->url(), $hidden, $secret, OtpauthUri::for($secret, $this->siteName(), $user->user_login)), $errors, $login);
            } catch (MissingEncryptionKeyException) {
                $errors->add('portcullis_unavailable', __('Two-factor authentication cannot be set up on this site: its encryption key is missing. Contact an administrator.', 'portcullis'));
            }
        }

        $this->draw($this->enrolment->intro($this->url(), $hidden, $postponable ? $this->requirement->daysLeft($user->ID) : null, $this->requirement->offersEmail(), array_map(static fn (SecondFactorMethod $method): string => $method->label(), $offered), $party instanceof PasskeyRelyingParty), $errors, $login);
    }

    /**
     * Where a first passkey can be set up: the site allows passkeys, the
     * library is there, and browsers accept this address.
     */
    private function firstPasskeyParty(): ?PasskeyRelyingParty
    {
        if (! $this->firstPasskey instanceof EnrolFirstPasskey || ! $this->requirement->offersPasskeys() || ! $this->firstPasskey->isAvailable()) {
            return null;
        }

        return $this->relyingParty?->relyingParty();
    }

    /**
     * Sets a passkey up as the second factor: the challenge belongs to this
     * sign-on and answers once. Its recovery codes are shown before any session.
     */
    private function enrolWithPasskey(WP_User $user, PendingLogin $login, string $token, string $hidden, string $asked, PasskeyRelyingParty $party): never
    {
        $errors = new WP_Error;

        if ($asked === 'passkey_confirm') {
            // Slashed by WordPress, like every posted value.
            $answer = $_POST['portcullis_passkey'] ?? null;
            $name = $_POST['portcullis_passkey_name'] ?? null;
            $codes = $this->firstPasskey?->confirm(
                $user->ID,
                is_string($answer) ? wp_unslash($answer) : '',
                $token,
                $party,
                is_string($name) ? wp_unslash($name) : '',
                __('Passkey', 'portcullis'),
            );

            if ($codes !== null) {
                // Sessions opened with the password alone end here.
                WP_Session_Tokens::get_instance($user->ID)->destroy_all();
                $this->pending->markEnrolled($token, $login);
                $this->draw($this->enrolment->codes($this->url(), $hidden, $codes, null, false, null, true), $errors, $login);
            }

            $errors->add('portcullis_rejected', __('The passkey could not be added. Try again.', 'portcullis'));
        }

        $options = $this->firstPasskey?->options(
            $user->ID,
            $token,
            $party,
            $this->siteName(),
            $user->user_login,
            $user->display_name !== '' ? $user->display_name : $user->user_login,
        );

        // A second factor was set up meanwhile: the sign-on starts again, and asks for it.
        if ($options === null) {
            $this->session->restart();
        }

        $this->draw($this->enrolment->passkey($this->url(), $hidden, $options)
            .'<p id="nav"><a href="'.esc_url($this->url()).'">'.esc_html__('Choose another method', 'portcullis').'</a></p>', $errors, $login);
    }

    private function enrolWithMethod(WP_User $user, PendingLogin $login, string $token, string $hidden, string $step, SecondFactorMethod $method): never
    {
        $errors = new WP_Error;

        if ($step === 'method_confirm') {
            $answer = $_POST['portcullis_code'] ?? null;
            $answer = is_string($answer) ? trim(wp_unslash($answer)) : '';
            $codes = null;
            $outcome = $this->verify->counted($user->ID, function () use ($user, $method, $answer, &$codes): bool {
                $codes = $this->enrolMethod->confirm($user->ID, $method, $answer);

                return $codes !== null;
            });

            if ($codes !== null) {
                // Sessions opened with the password alone end here.
                WP_Session_Tokens::get_instance($user->ID)->destroy_all();
                $this->pending->markEnrolled($token, $login);
                $this->draw($this->enrolment->codes($this->url(), $hidden, $codes, null, false, $method->label()), $errors, $login);
            }

            if ($outcome === SecondFactorOutcome::LockedOut) {
                status_header(429);
                $errors->add('portcullis_locked_out', __('Too many wrong codes. Wait 15 minutes before trying again.', 'portcullis'));
            } else {
                $errors->add('portcullis_rejected', __('That code is not valid.', 'portcullis'));
            }
        }

        $prompt = $this->verify->isLockedOut($user->ID) ? '' : $method->prompt($user->ID, $step === 'method_resend');

        $this->draw($this->enrolment->method($this->url(), $hidden, $method->id(), $method->label(), $prompt, $method->canResend()), $errors, $login);
    }

    private function enrolByEmail(WP_User $user, PendingLogin $login, string $token, string $hidden, string $asked): never
    {
        $errors = new WP_Error;

        if ($asked === 'email_confirm') {
            $code = $_POST['portcullis_code'] ?? null;
            $code = is_string($code) ? trim(wp_unslash($code)) : '';
            $codes = null;
            $outcome = $this->verify->counted($user->ID, function () use ($user, $code, &$codes): bool {
                $codes = $this->enrolEmail->confirm($user->ID, $code);

                return $codes !== null;
            });

            if ($codes !== null) {
                // Sessions opened with the password alone end here.
                WP_Session_Tokens::get_instance($user->ID)->destroy_all();
                $this->pending->markEnrolled($token, $login);
                $this->draw($this->enrolment->codes($this->url(), $hidden, $codes, null, true), $errors, $login);
            }

            if ($outcome === SecondFactorOutcome::LockedOut) {
                status_header(429);
                $errors->add('portcullis_locked_out', __('Too many wrong codes. Wait 15 minutes before trying again.', 'portcullis'));
            } else {
                $errors->add('portcullis_rejected', __('That code is not valid. Type the one in the latest email.', 'portcullis'));
            }
        }

        if (! $this->verify->isLockedOut($user->ID)) {
            EmailCodeSending::report($this->emails->send($user->ID, $asked === 'email_resend'), $asked === 'email_resend', $errors);
        }

        $this->draw($this->enrolment->email($this->url(), $hidden, EmailCodeSending::masked($user->user_email)), $errors, $login);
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
