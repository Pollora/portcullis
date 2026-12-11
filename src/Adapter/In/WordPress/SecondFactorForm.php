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

        // The field of a passkey-only account takes a recovery code, whatever the title says.
        $field = $title;

        if ($passkeyOnly) {
            $title = __('Use a passkey', 'portcullis');
            $field = __('Enter a recovery code', 'portcullis');
            $help = __('Confirm with a passkey of your account, or type one of the recovery codes you saved. Each code works once.', 'portcullis');
        }

        if ($byEmail) {
            $title = __('Enter the code sent by email', 'portcullis');
            $field = $title;
            /* translators: %s: email address, partly hidden */
            $help = sprintf(__('Type the 6-digit code sent to %s. It works for 10 minutes.', 'portcullis'), $emailedTo);
        }

        $added = $method !== null && ! $recovery;

        if ($added) {
            $title = $method;
            $field = $title;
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

        return '<form name="portcullisform" id="loginform" action="'.esc_url($action).'" method="post">'
            .'<h2 style="font-size:18px;line-height:1.3;margin:0 0 8px">'.esc_html($title).'</h2>'
            .'<p id="portcullis_help" style="margin-bottom:16px">'.esc_html($help).'</p>'
            .'<p><label class="screen-reader-text" for="portcullis_code">'.esc_html($field).'</label>'
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input" size="20" required autofocus style="font-family:monospace;text-align:center;letter-spacing:.2em" '.$attributes.' aria-describedby="portcullis_help"></p>'
            .'<input type="hidden" name="portcullis_proof" value="'.esc_attr($proof).'">'
            .($trustDays > 0
                ? '<p style="margin-bottom:16px"><label><input type="checkbox" name="portcullis_trust" value="1"> '.esc_html(sprintf(
                    /* translators: %d: number of days */
                    _n('Do not ask again on this browser for %d day', 'Do not ask again on this browser for %d days', $trustDays, 'portcullis'),
                    $trustDays,
                )).'</label></p>'
                : '')
            .'<p class="submit"><input type="submit" class="button button-primary button-large" style="width:100%" value="'.esc_attr__('Verify', 'portcullis').'"></p>'
            .($byEmail || ($added && $resends) ? '<p><button type="submit" name="portcullis_do" value="resend" class="button button-large" style="width:100%;margin-top:8px" formnovalidate>'.esc_html__('Send a new code', 'portcullis').'</button></p>' : '')
            .'</form>'
            .$passkey
            .'<p id="nav">'.($switchUrl === null ? '' : '<a href="'.esc_url($switchUrl).'">'.esc_html($switch).'</a><br>')
            .'<a href="'.esc_url($restartUrl).'">'.esc_html__('Sign in with another account', 'portcullis').'</a></p>';
    }

    /**
     * A button that signs with a passkey of the account instead of typing a
     * code. It shows once the script finds a browser able to; the code field
     * stays for every other case.
     *
     * @param  string  $action  URL the form posts to.
     * @param  string  $proof  Value tying the post to the pending sign-on.
     * @param  array<string, mixed>  $options  What `navigator.credentials.get()` is given.
     */
    public function passkey(string $action, string $proof, array $options): string
    {
        return '<form id="portcullis_passkey_form" data-ceremony="get" action="'.esc_url($action).'" method="post" style="margin-top:16px">'
            .'<input type="hidden" name="portcullis_proof" value="'.esc_attr($proof).'">'
            .'<input type="hidden" name="portcullis_do" value="passkey">'
            .'<input type="hidden" name="portcullis_passkey" value="">'
            .'<p id="portcullis_passkey_status" role="status" hidden style="margin-bottom:8px"'
            .' data-waiting="'.esc_attr__('Follow the instructions of your browser.', 'portcullis').'"'
            .' data-cancelled="'.esc_attr__('No passkey was used. Try again, or type a code.', 'portcullis').'"'
            .' data-unsupported="'.esc_attr__('This browser cannot use passkeys. Type a code instead.', 'portcullis').'"></p>'
            .'<button type="button" id="portcullis_passkey_start" class="button button-large" style="width:100%" hidden>'.esc_html__('Use a passkey', 'portcullis').'</button>'
            .'</form>'
            .'<script type="application/json" id="portcullis_passkey_options">'.wp_json_encode($options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES).'</script>'
            .'<script>'.file_get_contents($this->passkeyScript).'</script>';
    }
}
