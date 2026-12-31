<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsAccess;
use Pollora\Portcullis\Application\Service\AccountFactors;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\EnrolAuthenticator;
use Pollora\Portcullis\Application\Service\EnrolEmail;
use Pollora\Portcullis\Application\Service\EnrolFirstPasskey;
use Pollora\Portcullis\Application\Service\EnrolMethod;
use Pollora\Portcullis\Application\Service\EnrolPasskey;
use Pollora\Portcullis\Application\Service\KeepPasskeysOnly;
use Pollora\Portcullis\Application\Service\PasskeyChallenges;
use Pollora\Portcullis\Application\Service\RemoveSecondFactor;
use Pollora\Portcullis\Application\Service\RenewRecoveryCodes;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\SignInWithPasskey;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\OtpauthUri;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyEnrolment;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
use Pollora\Portcullis\Port\Out\PasskeyRelyingPartyPort;
use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use WP_Error;
use WP_User;

/**
 * Where signed-in users look after their own second factor.
 *
 * Served by `wp-login.php` rather than by the administration, so that customers
 * who never see it can use it too.
 *
 * A session alone changes nothing: setting a factor up asks for the password,
 * changing one asks for a code, or a passkey of the account.
 */
final class SecurityScreen
{
    public const string ACTION = 'portcullis_security';

    public function __construct(
        private readonly SecondFactorRequirement $requirement,
        private readonly SecondFactorStorePort $factors,
        private readonly VerifySecondFactor $verify,
        private readonly EnrolAuthenticator $enrol,
        private readonly RenewRecoveryCodes $codes,
        private readonly RemoveSecondFactor $remove,
        private readonly EnrolmentForms $forms,
        private readonly LoginPage $page,
        private readonly LoginStepPort $step,
        private readonly HookRegistrarPort $hooks,
        private readonly EmailCodes $emails,
        private readonly EnrolEmail $enrolEmail,
        private readonly TrustedBrowsers $browsers,
        private readonly SecondFactorMethodsPort $methods,
        private readonly EnrolMethod $enrolMethod,
        private readonly ?EnrolPasskey $passkeys = null,
        private readonly ?PasskeyRelyingPartyPort $relyingParty = null,
        private readonly ?SignInWithPasskey $confirmations = null,
        private readonly ?AccountFactors $standing = null,
        private readonly ?KeepPasskeysOnly $keepPasskeys = null,
        private readonly ?EnrolFirstPasskey $firstPasskey = null,
        private readonly ?ReviewPasswordless $offer = null,
    ) {}

    public function register(): void
    {
        $this->hooks->addAction('login_form_'.self::ACTION, [$this, 'show'], 10, 0);
        $this->hooks->addAction('show_user_profile', [$this, 'linkFromProfile'], 10, 0);
    }

    /**
     * @internal Hooked on `show_user_profile`.
     */
    public function linkFromProfile(): void
    {
        echo '<h2>'.esc_html__('Two-factor authentication', 'portcullis').'</h2>'
            .'<p><a class="button" href="'.esc_url(self::url()).'">'.esc_html__('Manage my second factor', 'portcullis').'</a></p>';
    }

    /**
     * @internal Hooked on `login_form_portcullis_security`.
     */
    public function show(): void
    {
        if (! is_user_logged_in()) {
            $this->step->redirect(wp_login_url(self::url()));
        }

        $user = wp_get_current_user();

        if (Account::protectedElsewhere($user)) {
            $this->draw($this->message(__('Your account is protected by the Two Factor plugin: manage it from your profile.', 'portcullis'), $user));
        }

        $nonce = $_POST['_wpnonce'] ?? null;
        $asked = is_string($nonce) && wp_verify_nonce($nonce, self::ACTION) && is_string($_POST['portcullis_do'] ?? null)
            ? $_POST['portcullis_do']
            : '';

        $protected = $this->factors->hasSecondFactor($user->ID);
        // Only a page drawn after the password or a code was checked carries this
        // mark, so a setup cannot be resumed by merely holding the session.
        $mark = $_POST['portcullis_mark'] ?? null;
        $marked = is_string($mark) && hash_equals($this->mark($user), $mark);

        if ($marked && $asked === 'confirm' && $this->factors->totpSecret($user->ID) === null) {
            $this->confirmApp($user);
        }

        $passkeys = $this->passkeys;
        $party = $protected && $passkeys instanceof EnrolPasskey ? $this->passkeyParty($passkeys) : null;

        // No mark: what allows the key in is the challenge this session was
        // given after a code, and which the answer spends.
        if ($passkeys instanceof EnrolPasskey && $party instanceof PasskeyRelyingParty && $asked === 'passkey_confirm') {
            $this->confirmPasskey($user, $passkeys, $party);
        }

        if (! $protected) {
            $firstParty = $this->firstPasskeyParty();

            // No mark: what allows the key in is the challenge this session was
            // given after the password, and which the answer spends.
            if ($firstParty instanceof PasskeyRelyingParty && $asked === 'passkey_confirm') {
                $this->confirmFirstPasskey($user, $firstParty);
            }

            if ($marked && str_starts_with($asked, 'email_') && $this->requirement->offersEmail()) {
                $this->setUpEmail($user, $asked);
            }

            if ($marked && str_starts_with($asked, 'method_')) {
                $this->setUpMethod($user, $asked);
            }

            $this->setUp($user, $asked);
        }

        $this->manage($user, $asked);
    }

    public static function url(): string
    {
        return site_url('wp-login.php?action='.self::ACTION, 'login_post');
    }

    private function setUp(WP_User $user, string $asked, WP_Error $errors = new WP_Error): never
    {
        $email = $this->requirement->offersEmail();
        $firstParty = $this->firstPasskeyParty();

        $offered = $this->enrolMethod->offeredTo($user->ID);
        $chosen = str_starts_with($asked, 'start_method:') ? substr($asked, strlen('start_method:')) : null;

        if ($asked === 'start' || ($asked === 'start_email' && $email) || ($asked === 'start_passkey' && $firstParty instanceof PasskeyRelyingParty) || ($chosen !== null && isset($offered[$chosen]))) {
            // Not unslashed: WordPress compares passwords as they were posted.
            $password = $_POST['portcullis_password'] ?? null;
            $password = is_string($password) ? trim($password) : '';
            $outcome = $this->verify->counted($user->ID, static fn (): bool => $password !== '' && wp_check_password($password, Account::passwordHash($user), $user->ID));

            if ($outcome === SecondFactorOutcome::Passed) {
                match (true) {
                    $asked === 'start' => $this->scan($user, $errors),
                    $firstParty instanceof PasskeyRelyingParty && $asked === 'start_passkey' => $this->addFirstPasskey($user, $firstParty),
                    $chosen !== null => $this->setUpMethod($user, 'method:'.$chosen),
                    default => $this->setUpEmail($user, $asked),
                };
            }

            $this->refuse($outcome, __('That password is not right.', 'portcullis'), $errors);
        }

        $added = '';

        foreach ($offered as $id => $method) {
            /* translators: %s: name of a second factor method */
            $added .= $this->button('start_method:'.$id, sprintf(__('Use %s instead', 'portcullis'), $method->label()), false);
        }

        // Read right above the choice of a passkey, when there is one: it names both ways.
        $intro = $firstParty instanceof PasskeyRelyingParty
            ? __('Add a second check at sign-in with an authenticator app on your phone, or with a passkey. It takes about 2 minutes.', 'portcullis')
            : __('Add a second check at sign-in with an authenticator app on your phone. It takes about 2 minutes.', 'portcullis');

        $this->draw($this->form(
            '<p style="margin-bottom:16px">'.esc_html($intro).'</p>'
            .'<p><label for="portcullis_password">'.esc_html__('Your password', 'portcullis').'</label>'
            .'<input type="password" name="portcullis_password" id="portcullis_password" class="input" required autocomplete="current-password"></p>'
            .$this->button('start', __('Set it up', 'portcullis'), true)
            .($firstParty instanceof PasskeyRelyingParty
                ? $this->button('start_passkey', __('Use a passkey', 'portcullis'), false)
                    .'<p style="margin-top:4px;color:#646970">'.esc_html__('A passkey confirms your sign-in with your fingerprint, face or device PIN.', 'portcullis').'</p>'
                : '')
            .($email
                ? $this->button('start_email', __('Receive codes by email instead', 'portcullis'), false)
                    .'<p style="margin-top:4px;color:#646970">'.esc_html__('Weaker protection: whoever can read your mailbox can sign in.', 'portcullis').'</p>'
                : '')
            .$added,
        ).$this->backLink($user), $errors);
    }

    private function setUpMethod(WP_User $user, string $asked): never
    {
        $errors = new WP_Error;
        [$step, $id] = explode(':', $asked, 2) + [1 => ''];
        $method = $this->enrolMethod->offeredTo($user->ID)[$id] ?? null;

        if (! $method instanceof SecondFactorMethod) {
            $this->setUp($user, '');
        }

        if ($step === 'method_confirm') {
            $answer = $this->postedCode();
            $codes = null;
            $outcome = $this->verify->counted($user->ID, function () use ($user, $method, $answer, &$codes): bool {
                $codes = $this->enrolMethod->confirm($user->ID, $method, $answer);

                return $codes !== null;
            });

            if ($codes !== null) {
                wp_destroy_other_sessions();
                $this->draw($this->forms->codes(self::url(), '', $codes, $this->back($user), false, $method->label()));
            }

            $this->refuse($outcome, __('That code is not valid.', 'portcullis'), $errors);
        }

        $prompt = $this->verify->isLockedOut($user->ID) ? '' : $method->prompt($user->ID, $step === 'method_resend');

        $this->draw($this->forms->method(self::url(), $this->hidden($user), $method->id(), $method->label(), $prompt, $method->canResend()), $errors);
    }

    private function setUpEmail(WP_User $user, string $asked): never
    {
        $errors = new WP_Error;

        if ($asked === 'email_confirm') {
            $code = $this->postedCode();
            $codes = null;
            $outcome = $this->verify->counted($user->ID, function () use ($user, $code, &$codes): bool {
                $codes = $this->enrolEmail->confirm($user->ID, $code);

                return $codes !== null;
            });

            if ($codes !== null) {
                wp_destroy_other_sessions();
                $this->draw($this->forms->codes(self::url(), '', $codes, $this->back($user), true));
            }

            $this->refuse($outcome, __('That code is not valid. Type the one in the latest email.', 'portcullis'), $errors);
        }

        $this->sendCode($user, $asked === 'email_resend', $errors);
        $this->draw($this->forms->email(self::url(), $this->hidden($user), EmailCodeSending::masked($user->user_email)), $errors);
    }

    private function confirmApp(WP_User $user): never
    {
        $errors = new WP_Error;
        $replaced = $this->factors->method($user->ID);
        $codes = $this->enrol->confirm($user->ID, $this->postedCode(), wp_get_session_token());

        if ($codes !== null) {
            if ($replaced !== null) {
                $this->methods->find($replaced)?->forget($user->ID);
            }

            wp_destroy_other_sessions();
            $this->draw($this->forms->codes(self::url(), '', $codes, $this->back($user)));
        }

        $errors->add('portcullis_rejected', __('That code is not valid. Check that the clock of your phone is right, then type the code currently shown.', 'portcullis'));
        $this->scan($user, $errors);
    }

    private function sendCode(WP_User $user, bool $asked, WP_Error $errors): void
    {
        if (! $this->verify->isLockedOut($user->ID)) {
            EmailCodeSending::report($this->emails->send($user->ID, $asked), $asked, $errors);
        }
    }

    private function postedCode(): string
    {
        $code = $_POST['portcullis_code'] ?? null;

        return is_string($code) ? trim(wp_unslash($code)) : '';
    }

    private function hidden(WP_User $user): string
    {
        return wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            .'<input type="hidden" name="portcullis_mark" value="'.esc_attr($this->mark($user)).'">';
    }

    private function scan(WP_User $user, WP_Error $errors): never
    {
        try {
            $secret = $this->enrol->key($user->ID, wp_get_session_token());
        } catch (MissingEncryptionKeyException) {
            $errors->add('portcullis_unavailable', __('Two-factor authentication cannot be set up on this site: its encryption key is missing. Contact an administrator.', 'portcullis'));
            $this->draw($this->message('', $user), $errors);
        }

        $hidden = $this->hidden($user);
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);

        $this->draw($this->forms->scan(self::url(), $hidden, $secret, OtpauthUri::for($secret, $site, $user->user_login)), $errors);
    }

    /**
     * Where passkeys can be added: allowed, checkable, and a site browsers
     * offer them to; `null` otherwise.
     */
    private function passkeyParty(EnrolPasskey $passkeys): ?PasskeyRelyingParty
    {
        if (! $this->requirement->offersPasskeys() || ! $passkeys->isAvailable()) {
            return null;
        }

        return $this->relyingParty?->relyingParty();
    }

    /**
     * Where a first passkey can be set up: allowed, checkable, and a site
     * browsers offer them to; `null` otherwise.
     */
    private function firstPasskeyParty(): ?PasskeyRelyingParty
    {
        if (! $this->firstPasskey instanceof EnrolFirstPasskey || ! $this->requirement->offersPasskeys() || ! $this->firstPasskey->isAvailable()) {
            return null;
        }

        return $this->relyingParty?->relyingParty();
    }

    /**
     * Hands the browser what to create the first passkey with. Only called
     * once the password was checked in this request.
     */
    private function addFirstPasskey(WP_User $user, PasskeyRelyingParty $party): never
    {
        $options = $this->firstPasskey?->options(
            $user->ID,
            wp_get_session_token(),
            $party,
            wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            $user->user_login,
            $user->display_name !== '' ? $user->display_name : $user->user_login,
        );

        // A second factor was set up meanwhile, from another session.
        if ($options === null) {
            $this->manage($user, '');
        }

        $this->draw($this->forms->passkey(self::url(), wp_nonce_field(self::ACTION, '_wpnonce', true, false), $options).$this->backLink($user));
    }

    /**
     * Keeps the first passkey, then shows its recovery codes. A refused answer
     * spent the challenge: the password is asked again.
     */
    private function confirmFirstPasskey(WP_User $user, PasskeyRelyingParty $party): never
    {
        // Slashed by WordPress, like every posted value.
        $answer = $_POST['portcullis_passkey'] ?? null;
        $name = $_POST['portcullis_passkey_name'] ?? null;

        $codes = $this->firstPasskey?->confirm(
            $user->ID,
            is_string($answer) ? wp_unslash($answer) : '',
            wp_get_session_token(),
            $party,
            is_string($name) ? wp_unslash($name) : '',
            __('Passkey', 'portcullis'),
        );

        if ($codes !== null) {
            wp_destroy_other_sessions();
            $this->draw($this->forms->codes(self::url(), '', $codes, $this->back($user), false, null, true));
        }

        $errors = new WP_Error;
        $errors->add('portcullis_rejected', __('The passkey could not be added. Type your password and try again.', 'portcullis'));
        $this->setUp($user, '', $errors);
    }

    private function confirmPasskey(WP_User $user, EnrolPasskey $passkeys, PasskeyRelyingParty $party): never
    {
        $errors = new WP_Error;
        // Slashed by WordPress, like every posted value.
        $answer = $_POST['portcullis_passkey'] ?? null;
        $name = $_POST['portcullis_passkey_name'] ?? null;

        $outcome = $passkeys->confirm(
            $user->ID,
            is_string($answer) ? wp_unslash($answer) : '',
            wp_get_session_token(),
            $party,
            is_string($name) ? wp_unslash($name) : '',
            __('Passkey', 'portcullis'),
        );

        match ($outcome) {
            PasskeyEnrolment::Added => $errors->add('portcullis_passkey_added', __('The passkey was added. You can use it at your next sign-in.', 'portcullis'), 'message'),
            PasskeyEnrolment::AlreadyKnown => $errors->add('portcullis_passkey_known', __('This passkey is already on your account.', 'portcullis')),
            PasskeyEnrolment::Rejected => $errors->add('portcullis_rejected', __('The passkey could not be added. Confirm with your second factor and try again.', 'portcullis')),
        };

        if ($outcome === PasskeyEnrolment::Added) {
            wp_destroy_other_sessions();
        }

        $this->manage($user, '', $errors);
    }

    private function addPasskey(WP_User $user, EnrolPasskey $passkeys, PasskeyRelyingParty $party): never
    {
        $options = $passkeys->options(
            $user->ID,
            wp_get_session_token(),
            $party,
            wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            $user->user_login,
            $user->display_name !== '' ? $user->display_name : $user->user_login,
        );

        $this->draw($this->forms->passkey(self::url(), wp_nonce_field(self::ACTION, '_wpnonce', true, false), $options).$this->backLink($user));
    }

    /**
     * @param  list<Passkey>  $keys
     */
    private function passkeyList(array $keys): string
    {
        $format = get_option('date_format');
        $format = is_string($format) && $format !== '' ? $format : 'Y-m-d';

        $items = '';

        foreach ($keys as $key) {
            $used = $key->usedAt === null
                ? __('never used', 'portcullis')
                /* translators: %s: a date */
                : sprintf(__('last used %s', 'portcullis'), wp_date($format, $key->usedAt));

            $items .= '<li style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:6px 0;border-bottom:1px solid #dcdcde">'
                .'<span><strong>'.esc_html($key->name).'</strong><br><small style="color:#646970">'
                /* translators: %s: a date */
                .esc_html(sprintf(__('added %s', 'portcullis'), wp_date($format, $key->createdAt)).', '.$used).'</small></span>'
                .'<button type="submit" name="portcullis_do" value="'.esc_attr('passkey_remove:'.Passkey::encode($key->id)).'" class="button-link">'
                /* translators: %s: name of a passkey */
                .'<span aria-hidden="true">'.esc_html__('Remove', 'portcullis').'</span><span class="screen-reader-text">'.esc_html(sprintf(__('Remove %s', 'portcullis'), $key->name)).'</span></button></li>';
        }

        return '<h3 style="font-size:14px;margin:20px 0 4px">'.esc_html__('Passkeys', 'portcullis').'</h3>'
            .'<p style="color:#646970;margin-bottom:8px">'.esc_html__('A passkey confirms your sign-in with your fingerprint, face or device PIN.', 'portcullis').'</p>'
            .($items === '' ? '' : '<ul style="margin:0 0 8px;list-style:none">'.$items.'</ul>')
            .$this->button('passkey_add', __('Add a passkey', 'portcullis'), false)
            .($keys === [] ? '' : $this->offered());
    }

    /**
     * To the people who may change the setting, once they hold a passkey: signing in with
     * it alone is available and off. Nothing for anyone else, and nothing when something
     * fixes the setting or it could not work.
     */
    private function offered(): string
    {
        if (! $this->offer instanceof ReviewPasswordless || ! current_user_can(SettingsAccess::capability()) || ! $this->offer->offerable()) {
            return '';
        }

        return '<p style="color:#646970;margin:12px 0 0">'
            .esc_html__('With a passkey you could sign in without a password or a code.', 'portcullis')
            .' <a href="'.esc_url(PasswordlessHealth::settingsUrl()).'">'.esc_html__('Turn it on in the settings', 'portcullis').'</a></p>';
    }

    private function manage(WP_User $user, string $asked, WP_Error $errors = new WP_Error): never
    {
        $required = $this->requirement->isRequiredFor(Account::roles($user));
        $byEmail = $this->factors->usesEmail($user->ID);
        $added = $this->factors->method($user->ID);
        $method = $added === null ? null : $this->methods->find($added);
        $label = $method?->label();
        $sends = $byEmail || $method?->canResend() === true;

        // The nonce is enough: it only asks for more.
        if ($asked === 'forget_browsers') {
            $this->browsers->forget($user->ID);
            $errors->add('portcullis_forgotten', __('Every browser will be asked for a code again.', 'portcullis'), 'message');
        }

        if ($byEmail && $asked === 'send') {
            $this->sendCode($user, true, $errors);
        }

        if ($method instanceof SecondFactorMethod && $asked === 'send' && ! $this->verify->isLockedOut($user->ID)) {
            $errors->add('portcullis_sent', esc_html($method->prompt($user->ID, true)), 'message');
        }

        $passkeys = $this->passkeys;
        $party = $passkeys instanceof EnrolPasskey ? $this->passkeyParty($passkeys) : null;
        $passkeys = $party instanceof PasskeyRelyingParty ? $passkeys : null;
        $removing = $passkeys instanceof EnrolPasskey && str_starts_with($asked, 'passkey_remove:') ? substr($asked, strlen('passkey_remove:')) : null;
        $adding = $passkeys instanceof EnrolPasskey && $asked === 'passkey_add';
        $passkeyOnly = $this->standing?->isPasskeyOnly($user->ID) === true;
        $canKeepPasskeys = $this->keepPasskeys instanceof KeepPasskeysOnly && $party instanceof PasskeyRelyingParty && $this->keepPasskeys->allows($user->ID, $party);
        // In an account protected by passkeys alone, the last one is its second factor: removing it turns it off.
        $last = $removing !== null && $passkeyOnly && $passkeys instanceof EnrolPasskey && count($passkeys->keys($user->ID)) === 1;

        if ($last && $required) {
            $errors->add('portcullis_passkey_last', __('Your role requires two-factor authentication: set up an authenticator app before you remove your last passkey.', 'portcullis'));
            $removing = null;
        }

        if ($asked === 'codes' || $adding || $removing !== null || ($asked === 'disable' && ! $required) || ($asked === 'app' && ($byEmail || $added !== null || $passkeyOnly))
            || ($asked === 'passkeys_only' && $canKeepPasskeys)) {
            $outcome = $this->confirmed($user, $party);

            if ($outcome === SecondFactorOutcome::Passed) {
                if ($asked === 'codes') {
                    $this->draw($this->forms->codes(self::url(), '', $this->codes->renew($user->ID), $this->back($user), $byEmail, $label));
                }

                if ($asked === 'app') {
                    $this->scan($user, $errors);
                }

                if ($adding && $party instanceof PasskeyRelyingParty) {
                    $this->addPasskey($user, $passkeys, $party);
                }

                if ($asked === 'passkeys_only' && $this->keepPasskeys instanceof KeepPasskeysOnly && $party instanceof PasskeyRelyingParty) {
                    $codes = $this->keepPasskeys->apply($user->ID, $party);

                    if ($codes !== null && $codes !== []) {
                        // None was left: without them, a lost passkey would lock the account out.
                        $this->draw($this->forms->codes(self::url(), '', $codes, $this->back($user), false));
                    }

                    if ($codes !== null) {
                        $errors->add('portcullis_passkeys_only', __('Your passkeys now confirm your sign-ins, or a recovery code.', 'portcullis'), 'message');
                    }

                    $this->manage($user, '', $errors);
                }

                if ($removing !== null && $passkeys instanceof EnrolPasskey && ! $last) {
                    $passkeys->remove($user->ID, $removing)
                        ? $errors->add('portcullis_passkey_removed', __('The passkey was removed.', 'portcullis'), 'message')
                        : $errors->add('portcullis_passkey_missing', __('That passkey was already removed.', 'portcullis'));

                    $this->manage($user, '', $errors);
                }

                $this->remove->remove($user->ID);
                $this->draw($this->message(__('Two-factor authentication is now off for your account.', 'portcullis'), $user));
            }

            $this->refuse($outcome, is_string($_POST['portcullis_passkey'] ?? null) && $_POST['portcullis_passkey'] !== '' && $party instanceof PasskeyRelyingParty
                ? __('That passkey could not be verified. Try again, or type a code.', 'portcullis')
                : __('That code is not valid.', 'portcullis'), $errors);
        }

        $left = count($this->factors->recoveryCodeHashes($user->ID));
        $status = match (true) {
            $passkeyOnly => __('Your passkeys protect your account.', 'portcullis'),
            /* translators: %s: name of a second factor method */
            $label !== null => sprintf(__('%s protects your account.', 'portcullis'), $label),
            $added !== null => __('Your second factor is not available on this site at the moment.', 'portcullis'),
            $byEmail => __('Codes sent by email protect your account. An authenticator app protects it better.', 'portcullis'),
            default => __('An authenticator app protects your account.', 'portcullis'),
        }
        /* translators: %d: number of recovery codes */
        .' '.sprintf(_n('%d recovery code left.', '%d recovery codes left.', $left, 'portcullis'), $left);

        if ($left <= 3) {
            $status .= ' '.__('Create new ones before you run out.', 'portcullis');
        }

        $trusted = $this->browsers->count($user->ID);
        $forget = '';
        // Issued last, once what was posted was checked: it takes the previous challenge.
        $confirmation = $this->confirmations instanceof SignInWithPasskey && $party instanceof PasskeyRelyingParty
            ? $this->confirmations->options($user->ID, wp_get_session_token(), $party, PasskeyChallenges::CONFIRM)
            : null;

        if ($trusted > 0) {
            /* translators: %d: number of browsers */
            $forget = '<p style="margin-top:16px">'.esc_html(sprintf(_n('%d trusted browser.', '%d trusted browsers.', $trusted, 'portcullis'), $trusted))
                .' <button type="submit" name="portcullis_do" value="forget_browsers" class="button-link" formnovalidate>'.esc_html__('Ask for a code everywhere again', 'portcullis').'</button></p>';
        }

        $this->draw($this->form(
            '<p style="margin-bottom:16px">'.esc_html($status).'</p>'
            .'<p><label for="portcullis_code">'.esc_html(match (true) {
                $passkeyOnly => __('To change something, type a recovery code.', 'portcullis'),
                $added !== null => __('To change something, confirm with your second factor or a recovery code.', 'portcullis'),
                $byEmail => __('To change something, type a code received by email or a recovery code.', 'portcullis'),
                default => __('To change something, type a code from your app or a recovery code.', 'portcullis'),
            }.($confirmation === null ? '' : ' '.__('Leave it empty to confirm with a passkey.', 'portcullis'))).'</label>'
            // Not required with a passkey: the script asks for one when it is empty.
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input"'.($confirmation === null ? ' required' : '').' autocomplete="one-time-code"></p>'
            .($confirmation === null ? '' : $this->forms->passkeyConfirmation($confirmation))
            // Enter submits the first button of a form: not the one asking for a code.
            .($sends
                ? '<button type="submit" name="portcullis_do" value="codes" hidden></button>'
                    .'<p style="margin:-8px 0 16px"><button type="submit" name="portcullis_do" value="send" class="button-link" formnovalidate>'.esc_html($byEmail ? __('Email me a code', 'portcullis') : __('Send a new code', 'portcullis')).'</button></p>'
                : '')
            .$this->button('codes', __('New recovery codes', 'portcullis'), true)
            .($byEmail || $added !== null
                ? $this->button('app', __('Use an authenticator app instead', 'portcullis'), false)
                : '')
            .($passkeyOnly ? $this->button('app', __('Set up an authenticator app', 'portcullis'), false) : '')
            .($canKeepPasskeys ? $this->button('passkeys_only', __('Keep only my passkeys', 'portcullis'), false) : '')
            .($required
                ? '<p style="margin-top:12px">'.esc_html__('Your role requires two-factor authentication: it cannot be turned off.', 'portcullis').'</p>'
                : $this->button('disable', __('Turn off', 'portcullis'), false))
            .($passkeys instanceof EnrolPasskey ? $this->passkeyList($passkeys->keys($user->ID)) : '')
            // Last: Enter in the field submits the first button.
            .$forget,
            $confirmation !== null,
        ).$this->backLink($user), $errors);
    }

    /**
     * Whether what was posted confirms a change: the passkey the script got,
     * or else the code typed. Both count against the limit of wrong answers.
     */
    private function confirmed(WP_User $user, ?PasskeyRelyingParty $party): SecondFactorOutcome
    {
        // Slashed by WordPress, like every posted value.
        $answer = $_POST['portcullis_passkey'] ?? null;
        $confirmations = $this->confirmations;

        if (is_string($answer) && $answer !== '' && $confirmations instanceof SignInWithPasskey && $party instanceof PasskeyRelyingParty) {
            $answer = wp_unslash($answer);

            return $this->verify->counted($user->ID, static fn (): bool => $confirmations->confirm($user->ID, $answer, wp_get_session_token(), $party, PasskeyChallenges::CONFIRM));
        }

        try {
            return $this->verify->verify($user->ID, $this->postedCode());
        } catch (MissingEncryptionKeyException|UndecryptableSecretException) {
            return SecondFactorOutcome::Rejected;
        }
    }

    private function refuse(SecondFactorOutcome $outcome, string $rejected, WP_Error $errors): void
    {
        if ($outcome === SecondFactorOutcome::LockedOut) {
            status_header(429);
            $errors->add('portcullis_locked_out', __('Too many wrong codes. Wait 15 minutes before trying again.', 'portcullis'));

            return;
        }

        $errors->add('portcullis_rejected', $rejected);
    }

    private function draw(string $html, WP_Error $errors = new WP_Error): never
    {
        $this->page->draw(__('Account security', 'portcullis'), $html, $errors);
    }

    private function form(string $body, bool $confirmsWithPasskey = false): string
    {
        return '<form id="loginform"'.($confirmsWithPasskey ? ' data-ceremony="confirm"' : '').' action="'.esc_url(self::url()).'" method="post">'
            .wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            .'<h2 style="font-size:18px;line-height:1.3;margin:0 0 8px">'.esc_html__('Two-factor authentication', 'portcullis').'</h2>'
            .$body.'</form>';
    }

    private function button(string $value, string $label, bool $primary): string
    {
        return '<button type="submit" name="portcullis_do" value="'.esc_attr($value).'" class="button button-large'.($primary ? ' button-primary' : '').'" style="width:100%;margin-top:8px">'.esc_html($label).'</button>';
    }

    private function message(string $text, WP_User $user): string
    {
        return ($text === '' ? '' : '<p class="message">'.esc_html($text).'</p>').$this->backLink($user);
    }

    private function backLink(WP_User $user): string
    {
        return '<p id="nav"><a href="'.esc_url($this->back($user)).'">'.esc_html__('Back to my account', 'portcullis').'</a></p>';
    }

    private function back(WP_User $user): string
    {
        return user_can($user, 'read') ? admin_url('profile.php') : home_url();
    }

    private function mark(WP_User $user): string
    {
        return wp_hash($user->ID.'|'.($this->factors->candidate($user->ID) ?? ''), 'nonce');
    }
}
