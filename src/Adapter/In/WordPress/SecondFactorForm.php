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
     */
    public function render(string $action, string $switchUrl, string $restartUrl, string $proof, bool $recovery, string $site): string
    {
        $title = $recovery
            ? __('Enter a recovery code', 'portcullis')
            : __('Enter the 6-digit code', 'portcullis');

        $help = $recovery
            ? __('Type one of the recovery codes you saved. Each code works once.', 'portcullis')
            /* translators: %s: name of the site */
            : sprintf(__('Open your authenticator app and copy the code shown for “%s”.', 'portcullis'), $site);

        $attributes = $recovery
            ? 'autocomplete="off" autocapitalize="off" spellcheck="false"'
            : 'autocomplete="one-time-code" inputmode="numeric" maxlength="7"';

        $switch = $recovery
            ? __('Use my authenticator app', 'portcullis')
            : __('Use a recovery code', 'portcullis');

        return '<form name="portcullisform" id="loginform" action="'.esc_url($action).'" method="post">'
            .'<h2 style="font-size:18px;line-height:1.3;margin:0 0 8px">'.esc_html($title).'</h2>'
            .'<p id="portcullis_help" style="margin-bottom:16px">'.esc_html($help).'</p>'
            .'<p><label class="screen-reader-text" for="portcullis_code">'.esc_html($title).'</label>'
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input" size="20" required autofocus style="font-family:monospace;text-align:center;letter-spacing:.2em" '.$attributes.' aria-describedby="portcullis_help"></p>'
            .'<input type="hidden" name="portcullis_proof" value="'.esc_attr($proof).'">'
            .'<p class="submit"><input type="submit" class="button button-primary button-large" style="width:100%" value="'.esc_attr__('Verify', 'portcullis').'"></p>'
            .'</form>'
            .'<p id="nav"><a href="'.esc_url($switchUrl).'">'.esc_html($switch).'</a><br>'
            .'<a href="'.esc_url($restartUrl).'">'.esc_html__('Sign in with another account', 'portcullis').'</a></p>';
    }
}
