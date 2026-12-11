<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

/**
 * Markup of the code screen, drawn inside the WordPress login page.
 *
 * One field and one button, with the way out right under them. Works without
 * JavaScript.
 */
final class SecondFactorForm
{
    /**
     * @param  string  $passkeyScript  Path of the script that asks the browser for a passkey.
     */
    public function __construct(
        private readonly string $passkeyScript = __DIR__.'/../../../../assets/passkey.js',
    ) {}

    /**
     * @param  string  $action  URL the form posts to.
     * @param  string  $switchUrl  URL of the other kind of code.
     * @param  string  $restartUrl  URL of the password form.
     * @param  string  $proof  Value tying the post to the pending sign-on.
     * @param  bool  $recovery  Whether a recovery code is asked for.
     * @param  string  $site  Name of the site, as the authenticator app lists it.
     * @param  string|null  $emailedTo  Masked address the codes go to, `null` for an authenticator app.
     * @param  int  $trustDays  Days the browser can be trusted, 0 not to offer it.
     * @param  string|null  $method  Name of the added method of the account, `null` for a built-in one.
     * @param  string  $prompt  What the added method asks to do.
     * @param  bool  $resends  Whether the added method can send again.
     * @param  string  $passkey  What {@see self::passkey()} drew, to offer a passkey instead.
     * @param  bool  $passkeyOnly  Whether the account has passkeys alone: the field takes its recovery codes.
     */
    public function render(string $action, ?string $switchUrl, string $restartUrl, string $proof, bool $recovery, string $site, ?string $emailedTo = null, int $trustDays = 0, ?string $method = null, string $prompt = '', bool $resends = false, string $passkey = '', bool $passkeyOnly = false): string
    {
        $byEmail = $emailedTo !== null && ! $recovery;
        $title = $recovery
            ? __('Enter a recovery code', 'portcullis')
            : __('Enter the 6-digit code', 'portcullis');

        $help = $recovery
            ? __('Type one of the recovery codes you saved. Each code works once.', 'portcullis')
            /* translators: %s: name of the site */
            : sprintf(__('Open your authenticator app and copy the code shown for “%s”.', 'portcullis'), $site);

        if ($passkeyOnly) {
            $title = __('Use a passkey', 'portcullis');
            $help = __('Confirm with a passkey of your account, or type one of the recovery codes you saved. Each code works once.', 'portcullis');
        }

        if ($byEmail) {
            $title = __('Enter the code sent by email', 'portcullis');
            /* translators: %s: email address, partly hidden */
            $help = sprintf(__('Type the 6-digit code sent to %s. It works for 10 minutes.', 'portcullis'), $emailedTo);
        }

        $added = $method !== null && ! $recovery;

        if ($added) {
            $title = $method;
            $help = $prompt;
        }

        // An added method says nothing about the shape of its answers.
        $attributes = match (true) {
            $recovery => 'autocomplete="off" autocapitalize="off" spellcheck="false"',
            $added => 'autocomplete="one-time-code" autocapitalize="off" spellcheck="false"',
            default => 'autocomplete="one-time-code" inputmode="numeric" maxlength="7"',
        };

        $switch = match (true) {
            ! $recovery => __('Use a recovery code', 'portcullis'),
            /* translators: %s: name of a second factor method */
            $method !== null => sprintf(__('Use %s', 'portcullis'), $method),
            $emailedTo !== null => __('Receive a code by email', 'portcullis'),
            default => __('Use my authenticator app', 'portcullis'),
        };

        $heading = '<h2 style="font-size:18px;line-height:1.3;margin:0 0 8px">'.esc_html($title).'</h2>'
            .'<p id="portcullis_help" style="margin-bottom:16px">'.esc_html($help).'</p>';

        $trust = $trustDays > 0
            ? '<p style="margin-bottom:16px"><label><input type="checkbox" name="portcullis_trust" value="1"> '.esc_html(sprintf(
                /* translators: %d: number of days */
                _n('Do not ask again on this browser for %d day', 'Do not ask again on this browser for %d days', $trustDays, 'portcullis'),
                $trustDays,
            )).'</label></p>'
            : '';

        // Passkeys alone: the passkey comes first, and the field of recovery codes is the way out under it.
        if ($passkeyOnly) {
            return $this->passkeyFirst($action, $proof, $heading, $trust, $attributes, $passkey)
                .$this->nav($switchUrl, $switch, $restartUrl);
        }

        return '<form name="portcullisform" id="loginform" action="'.esc_url($action).'" method="post">'
            .$heading
            .'<p><label class="screen-reader-text" for="portcullis_code">'.esc_html($title).'</label>'
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input" size="20" required autofocus style="font-family:monospace;text-align:center;letter-spacing:.2em" '.$attributes.' aria-describedby="portcullis_help"></p>'
            .'<input type="hidden" name="portcullis_proof" value="'.esc_attr($proof).'">'
            .$trust
            .'<p class="submit"><input type="submit" class="button button-primary button-large" style="width:100%" value="'.esc_attr__('Verify', 'portcullis').'"></p>'
            .($byEmail || ($added && $resends) ? '<p><button type="submit" name="portcullis_do" value="resend" class="button button-large" style="width:100%;margin-top:8px" formnovalidate>'.esc_html__('Send a new code', 'portcullis').'</button></p>' : '')
            .'</form>'
            .$passkey
            .$this->nav($switchUrl, $switch, $restartUrl);
    }

    /**
     * A button that signs with a passkey of the account instead of typing a
     * code. It shows once the script finds a browser able to; the code field
     * stays for every other case.
     *
     * @param  string  $action  URL the form posts to.
     * @param  string  $proof  Value tying the post to the pending sign-on.
     * @param  array<string, mixed>  $options  What `navigator.credentials.get()` is given.
     * @param  bool  $first  Whether the passkey is the main way on, as for an account of passkeys alone: its button is the main one and takes the focus.
     */
    public function passkey(string $action, string $proof, array $options, bool $first = false): string
    {
        return '<form id="portcullis_passkey_form" data-ceremony="get"'.($first ? ' data-first' : '').' action="'.esc_url($action).'" method="post"'.($first ? '' : ' style="margin-top:16px"').'>'
            .'<input type="hidden" name="portcullis_proof" value="'.esc_attr($proof).'">'
            .'<input type="hidden" name="portcullis_do" value="passkey">'
            .'<input type="hidden" name="portcullis_passkey" value="">'
            .'<p id="portcullis_passkey_status" role="status" hidden style="margin-bottom:8px"'
            .' data-waiting="'.esc_attr__('Follow the instructions of your browser.', 'portcullis').'"'
            .' data-cancelled="'.esc_attr($first ? __('No passkey was used. Try again, or type a recovery code.', 'portcullis') : __('No passkey was used. Try again, or type a code.', 'portcullis')).'"'
            .' data-unsupported="'.esc_attr($first ? __('This browser cannot use passkeys. Type a recovery code instead.', 'portcullis') : __('This browser cannot use passkeys. Type a code instead.', 'portcullis')).'"></p>'
            .'<button type="button" id="portcullis_passkey_start" class="'.($first ? 'button button-primary' : 'button').' button-large" style="width:100%" hidden>'.esc_html__('Use a passkey', 'portcullis').'</button>'
            .'</form>'
            .'<script type="application/json" id="portcullis_passkey_options">'.wp_json_encode($options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES).'</script>'
            .'<script>'.file_get_contents($this->passkeyScript).'</script>';
    }

    /**
     * The code screen of an account of passkeys alone. The passkey form holds the
     * heading, the box to trust the browser and the main button; the recovery
     * codes sit in a form of their own under it, with a label anyone can read.
     *
     * Without a passkey to offer, the field of recovery codes is the only way on,
     * so it keeps the heading and the main button.
     *
     * @param  string  $passkey  What {@see self::passkey()} drew, empty when no passkey can be used.
     */
    private function passkeyFirst(string $action, string $proof, string $heading, string $trust, string $attributes, string $passkey): string
    {
        $scripts = (int) strpos($passkey, '<script');
        $opened = (int) strpos($passkey, '>') + 1;
        $offered = $passkey !== '';

        $codes = '<form name="portcullisform" id="loginform" action="'.esc_url($action).'" method="post">'
            .($offered ? '' : $heading)
            .'<p><label for="portcullis_code">'.esc_html($offered ? __('Or type a recovery code', 'portcullis') : __('Enter a recovery code', 'portcullis')).'</label>'
            // With a passkey, the script puts the focus on its button, or here when the browser cannot use one.
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input" size="20" required'.($offered ? '' : ' autofocus').' style="font-family:monospace;text-align:center;letter-spacing:.2em" '.$attributes.' aria-describedby="portcullis_help"></p>'
            .'<input type="hidden" name="portcullis_proof" value="'.esc_attr($proof).'">'
            .'<p class="submit"><input type="submit" class="'.($offered ? 'button' : 'button button-primary').' button-large" style="width:100%" value="'.esc_attr__('Verify', 'portcullis').'"></p>'
            .'</form>';

        if (! $offered) {
            return $codes;
        }

        // The scripts go after both forms: they look for the field of recovery codes.
        return substr($passkey, 0, $opened).$heading.$trust.substr($passkey, $opened, $scripts - $opened)
            .$codes
            .substr($passkey, $scripts);
    }

    /**
     * The links under the forms: the other kind of code, and back to the password.
     */
    private function nav(?string $switchUrl, string $switch, string $restartUrl): string
    {
        return '<p id="nav">'.($switchUrl === null ? '' : '<a href="'.esc_url($switchUrl).'">'.esc_html($switch).'</a><br>')
            .'<a href="'.esc_url($restartUrl).'">'.esc_html__('Sign in with another account', 'portcullis').'</a></p>';
    }
}
