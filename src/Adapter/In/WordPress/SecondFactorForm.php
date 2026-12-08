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
     */
    public function render(string $action, ?string $switchUrl, string $restartUrl, string $proof, bool $recovery, string $site, ?string $emailedTo = null, int $trustDays = 0, ?string $method = null, string $prompt = '', bool $resends = false): string
    {
        $byEmail = $emailedTo !== null && ! $recovery;
        $title = $recovery
            ? __('Enter a recovery code', 'portcullis')
            : __('Enter the 6-digit code', 'portcullis');

        $help = $recovery
            ? __('Type one of the recovery codes you saved. Each code works once.', 'portcullis')
            /* translators: %s: name of the site */
            : sprintf(__('Open your authenticator app and copy the code shown for “%s”.', 'portcullis'), $site);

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

        return '<form name="portcullisform" id="loginform" action="'.esc_url($action).'" method="post">'
            .'<h2 style="font-size:18px;line-height:1.3;margin:0 0 8px">'.esc_html($title).'</h2>'
            .'<p id="portcullis_help" style="margin-bottom:16px">'.esc_html($help).'</p>'
            .'<p><label class="screen-reader-text" for="portcullis_code">'.esc_html($title).'</label>'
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
            .'<p id="nav">'.($switchUrl === null ? '' : '<a href="'.esc_url($switchUrl).'">'.esc_html($switch).'</a><br>')
            .'<a href="'.esc_url($restartUrl).'">'.esc_html__('Sign in with another account', 'portcullis').'</a></p>';
    }
}
