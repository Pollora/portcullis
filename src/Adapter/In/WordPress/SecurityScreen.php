<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Application\Service\EnrolAuthenticator;
use Pollora\Portcullis\Application\Service\RemoveSecondFactor;
use Pollora\Portcullis\Application\Service\RenewRecoveryCodes;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\OtpauthUri;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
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
 * changing one asks for a code.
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

        if ($this->factors->totpSecret($user->ID) === null) {
            $this->setUp($user, $asked);
        }

        $this->manage($user, $asked);
    }

    public static function url(): string
    {
        return site_url('wp-login.php?action='.self::ACTION, 'login_post');
    }

    private function setUp(WP_User $user, string $asked): never
    {
        $errors = new WP_Error;

        if ($asked === 'start') {
            // Not unslashed: WordPress compares passwords as they were posted.
            $password = $_POST['portcullis_password'] ?? null;
            $password = is_string($password) ? trim($password) : '';
            $outcome = $this->verify->counted($user->ID, static fn (): bool => $password !== '' && wp_check_password($password, Account::passwordHash($user), $user->ID));

            if ($outcome === SecondFactorOutcome::Passed) {
                $this->scan($user, $errors);
            }

            $this->refuse($outcome, __('That password is not right.', 'portcullis'), $errors);
        }

        // Only a page drawn after the password check carries this mark, so the
        // key is never shown again to someone who merely holds the session.
        $mark = $_POST['portcullis_mark'] ?? null;

        if ($asked === 'confirm' && is_string($mark) && hash_equals($this->mark($user), $mark)) {
            $code = $_POST['portcullis_code'] ?? null;
            $codes = $this->enrol->confirm($user->ID, is_string($code) ? trim(wp_unslash($code)) : '');

            if ($codes !== null) {
                wp_destroy_other_sessions();
                $this->draw($this->forms->codes(self::url(), '', $codes, $this->back($user)));
            }

            $errors->add('portcullis_rejected', __('That code is not valid. Check that the clock of your phone is right, then type the code currently shown.', 'portcullis'));
            $this->scan($user, $errors);
        }

        $this->draw($this->form(
            '<p style="margin-bottom:16px">'.esc_html__('Add a second check at sign-in with an authenticator app on your phone. It takes about 2 minutes.', 'portcullis').'</p>'
            .'<p><label for="portcullis_password">'.esc_html__('Your password', 'portcullis').'</label>'
            .'<input type="password" name="portcullis_password" id="portcullis_password" class="input" required autocomplete="current-password"></p>'
            .$this->button('start', __('Set it up', 'portcullis'), true),
        ).$this->backLink($user), $errors);
    }

    private function scan(WP_User $user, WP_Error $errors): never
    {
        try {
            $secret = $this->enrol->key($user->ID);
        } catch (MissingEncryptionKeyException) {
            $errors->add('portcullis_unavailable', __('Two-factor authentication cannot be set up on this site: its encryption key is missing. Contact an administrator.', 'portcullis'));
            $this->draw($this->message('', $user), $errors);
        }

        $hidden = wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            .'<input type="hidden" name="portcullis_mark" value="'.esc_attr($this->mark($user)).'">';
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);

        $this->draw($this->forms->scan(self::url(), $hidden, $secret, OtpauthUri::for($secret, $site, $user->user_login)), $errors);
    }

    private function manage(WP_User $user, string $asked): never
    {
        $errors = new WP_Error;
        $required = $this->requirement->isRequiredFor(Account::roles($user));

        if ($asked === 'codes' || ($asked === 'disable' && ! $required)) {
            $code = $_POST['portcullis_code'] ?? null;

            try {
                $outcome = $this->verify->verify($user->ID, is_string($code) ? trim(wp_unslash($code)) : '');
            } catch (MissingEncryptionKeyException|UndecryptableSecretException) {
                $outcome = SecondFactorOutcome::Rejected;
            }

            if ($outcome === SecondFactorOutcome::Passed && $asked === 'codes') {
                $this->draw($this->forms->codes(self::url(), '', $this->codes->renew($user->ID), $this->back($user)));
            }

            if ($outcome === SecondFactorOutcome::Passed) {
                $this->remove->remove($user->ID);
                $this->draw($this->message(__('Two-factor authentication is now off for your account.', 'portcullis'), $user));
            }

            $this->refuse($outcome, __('That code is not valid.', 'portcullis'), $errors);
        }

        $left = count($this->factors->recoveryCodeHashes($user->ID));
        /* translators: %d: number of recovery codes */
        $status = __('An authenticator app protects your account.', 'portcullis').' '.sprintf(_n('%d recovery code left.', '%d recovery codes left.', $left, 'portcullis'), $left);

        if ($left <= 3) {
            $status .= ' '.__('Create new ones before you run out.', 'portcullis');
        }

        $this->draw($this->form(
            '<p style="margin-bottom:16px">'.esc_html($status).'</p>'
            .'<p><label for="portcullis_code">'.esc_html__('To change something, type a code from your app or a recovery code.', 'portcullis').'</label>'
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input" required autocomplete="one-time-code"></p>'
            .$this->button('codes', __('New recovery codes', 'portcullis'), true)
            .($required
                ? '<p style="margin-top:12px">'.esc_html__('Your role requires two-factor authentication: it cannot be turned off.', 'portcullis').'</p>'
                : $this->button('disable', __('Turn off', 'portcullis'), false)),
        ).$this->backLink($user), $errors);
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

    private function form(string $body): string
    {
        return '<form id="loginform" action="'.esc_url(self::url()).'" method="post">'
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
