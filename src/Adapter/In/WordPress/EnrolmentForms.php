<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\TotpSecret;

/**
 * Markup of the three steps that set a second factor up.
 *
 * One thing to do per screen. Everything works without JavaScript except the
 * picture of the QR code, whose key can be typed instead.
 *
 * Arguments named `$hidden` are the escaped hidden fields proving where a post
 * comes from.
 */
final class EnrolmentForms
{
    private const string HEADING = '<h2 style="font-size:18px;line-height:1.3;margin:0 0 8px">';

    private const string WIDE = ' style="width:100%;margin-top:8px"';

    /**
     * @param  string  $script  Path of the library that draws QR codes.
     */
    public function __construct(
        private readonly string $script = __DIR__.'/../../../../assets/vendor/qrcode-generator.js',
        private readonly string $passkeyScript = __DIR__.'/../../../../assets/passkey.js',
    ) {}

    /**
     * Step 1: why, and how long it takes.
     *
     * @param  int|null  $daysLeft  Days it can still be put off, `null` when it cannot.
     * @param  bool  $email  Whether codes by email can be chosen instead of an app.
     * @param  array<string, string>  $methods  Added methods that can be chosen, label by identifier.
     * @param  bool  $passkey  Whether a passkey can be chosen instead of an app.
     */
    public function intro(string $action, string $hidden, ?int $daysLeft, bool $email = false, array $methods = [], bool $passkey = false): string
    {
        // Read right above the choice of a passkey, when there is one: it names both ways.
        $text = $passkey
            ? __('Your account needs a second check at sign-in. It takes about 2 minutes, with an authenticator app on your phone (Google Authenticator, 1Password, Bitwarden…), or with a passkey.', 'portcullis')
            : __('Your account needs a second check at sign-in. It takes about 2 minutes, with an authenticator app on your phone (Google Authenticator, 1Password, Bitwarden…).', 'portcullis');

        if ($daysLeft !== null) {
            /* translators: %d: number of days */
            $text .= ' '.sprintf(_n('You have %d day left.', 'You have %d days left.', $daysLeft, 'portcullis'), $daysLeft);
        }

        $later = $daysLeft === null ? '' : '<button type="submit" name="portcullis_do" value="later" class="button button-large"'.self::WIDE.'>'.esc_html__('Later', 'portcullis').'</button>';

        $byEmail = $email
            ? '<button type="submit" name="portcullis_do" value="email" class="button button-large"'.self::WIDE.'>'.esc_html__('Receive codes by email instead', 'portcullis').'</button>'
                .'<p style="margin:4px 0 8px;color:#646970">'.esc_html__('Weaker protection: whoever can read your mailbox can sign in.', 'portcullis').'</p>'
            : '';

        $byPasskey = $passkey
            ? '<button type="submit" name="portcullis_do" value="passkey_start" class="button button-large"'.self::WIDE.'>'.esc_html__('Use a passkey', 'portcullis').'</button>'
                .'<p style="margin:4px 0 8px;color:#646970">'.esc_html__('A passkey confirms your sign-in with your fingerprint, face or device PIN.', 'portcullis').'</p>'
            : '';

        $added = '';

        foreach ($methods as $id => $label) {
            /* translators: %s: name of a second factor method */
            $added .= '<button type="submit" name="portcullis_do" value="method:'.esc_attr($id).'" class="button button-large"'.self::WIDE.'>'.esc_html(sprintf(__('Use %s instead', 'portcullis'), $label)).'</button>';
        }

        return $this->form($action, $hidden, $this->progress(1)
            .self::HEADING.esc_html__('Protect your account', 'portcullis').'</h2>'
            .'<p style="margin-bottom:16px">'.esc_html($text).'</p>'
            .'<button type="submit" name="portcullis_do" value="start" class="button button-primary button-large"'.self::WIDE.'>'.esc_html__('Continue', 'portcullis').'</button>'
            .$byPasskey
            .$byEmail
            .$added
            .$later);
    }

    /**
     * Step 2: scan the key, then prove the app holds it.
     *
     * @param  string  $uri  What the QR code encodes.
     */
    public function scan(string $action, string $hidden, TotpSecret $secret, string $uri): string
    {
        return $this->form($action, $hidden, $this->progress(2)
            .self::HEADING.esc_html__('Scan, then confirm', 'portcullis').'</h2>'
            .'<p>'.esc_html__('1. In your authenticator app, add an account and scan this code.', 'portcullis').'</p>'
            .'<div id="portcullis_qr" data-uri="'.esc_attr($uri).'" role="img" aria-label="'.esc_attr__('QR code to scan', 'portcullis').'" style="width:200px;margin:12px auto"></div>'
            .'<details style="margin-bottom:16px"><summary>'.esc_html__('I cannot scan: show the key', 'portcullis').'</summary>'
            .'<p style="margin-top:8px"><code style="user-select:all;word-break:break-all">'.esc_html(implode(' ', str_split($secret->toBase32(), 4))).'</code></p></details>'
            .'<p><label for="portcullis_code">'.esc_html__('2. Type the 6-digit code the app shows.', 'portcullis').'</label>'
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input" size="20" required autocomplete="one-time-code" inputmode="numeric" maxlength="7" style="font-family:monospace;text-align:center;letter-spacing:.2em"></p>'
            .'<button type="submit" name="portcullis_do" value="confirm" class="button button-primary button-large"'.self::WIDE.'>'.esc_html__('Verify and continue', 'portcullis').'</button>')
            .$this->drawQr();
    }

    /**
     * Step 2 for codes by email: prove they arrive.
     *
     * @param  string  $emailedTo  Address the code went to, partly hidden.
     */
    public function email(string $action, string $hidden, string $emailedTo): string
    {
        return $this->form($action, $hidden, $this->progress(2)
            .self::HEADING.esc_html__('Check your mailbox', 'portcullis').'</h2>'
            .'<p><label for="portcullis_code">'.esc_html(sprintf(
                /* translators: %s: email address, partly hidden */
                __('Type the 6-digit code sent to %s. It works for 10 minutes.', 'portcullis'),
                $emailedTo,
            )).'</label>'
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input" size="20" required autocomplete="one-time-code" inputmode="numeric" maxlength="7" style="font-family:monospace;text-align:center;letter-spacing:.2em"></p>'
            .'<button type="submit" name="portcullis_do" value="email_confirm" class="button button-primary button-large"'.self::WIDE.'>'.esc_html__('Verify and continue', 'portcullis').'</button>'
            .'<button type="submit" name="portcullis_do" value="email_resend" class="button button-large"'.self::WIDE.' formnovalidate>'.esc_html__('Send a new code', 'portcullis').'</button>');
    }

    /**
     * Step 2 for an added method: prove it works.
     *
     * @param  string  $prompt  What the method asks to do.
     * @param  bool  $resends  Whether it can send again.
     */
    public function method(string $action, string $hidden, string $id, string $label, string $prompt, bool $resends): string
    {
        return $this->form($action, $hidden, $this->progress(2)
            .self::HEADING.esc_html($label).'</h2>'
            .'<p><label for="portcullis_code">'.esc_html($prompt).'</label>'
            .'<input type="text" name="portcullis_code" id="portcullis_code" class="input" size="20" required autocomplete="one-time-code" autocapitalize="off" spellcheck="false" style="font-family:monospace;text-align:center"></p>'
            .'<button type="submit" name="portcullis_do" value="method_confirm:'.esc_attr($id).'" class="button button-primary button-large"'.self::WIDE.'>'.esc_html__('Verify and continue', 'portcullis').'</button>'
            .($resends
                ? '<button type="submit" name="portcullis_do" value="method_resend:'.esc_attr($id).'" class="button button-large"'.self::WIDE.' formnovalidate>'.esc_html__('Send a new code', 'portcullis').'</button>'
                : ''));
    }

    /**
     * Step 3: the recovery codes, shown this once.
     *
     * @param  list<string>  $codes
     * @param  string|null  $backUrl  Where "Done" leads; `null` to finish a sign-on instead.
     * @param  bool  $byEmail  Whether they stand in for emailed codes rather than for a phone.
     * @param  string|null  $method  Name of the added method they stand in for.
     * @param  bool  $passkey  Whether they stand in for a passkey.
     */
    public function codes(string $action, string $hidden, array $codes, ?string $backUrl = null, bool $byEmail = false, ?string $method = null, bool $passkey = false): string
    {
        $list = '';

        foreach ($codes as $code) {
            $list .= '<li style="margin:0"><code>'.esc_html($code).'</code></li>';
        }

        $text = implode("\n", $codes)."\n";

        $end = $backUrl === null
            ? '<p><label><input type="checkbox" required> '.esc_html__('I have saved them somewhere safe', 'portcullis').'</label></p>'
                .'<button type="submit" name="portcullis_do" value="finish" class="button button-primary button-large"'.self::WIDE.'>'.esc_html__('Finish', 'portcullis').'</button>'
            : '<p><a class="button button-primary button-large" style="width:100%;text-align:center" href="'.esc_url($backUrl).'">'.esc_html__('Done', 'portcullis').'</a></p>';

        return $this->form($action, $hidden, $this->progress(3)
            .self::HEADING.esc_html__('Keep these recovery codes', 'portcullis').'</h2>'
            .'<p>'.esc_html(match (true) {
                /* translators: %s: name of a second factor method */
                $method !== null => sprintf(__('They sign you in when %s is not at hand. Each one works once. They will not be shown again.', 'portcullis'), $method),
                $byEmail => __('They sign you in when an email does not arrive. Each one works once. They will not be shown again.', 'portcullis'),
                $passkey => __('They sign you in if you lose your passkey. Each one works once. They will not be shown again.', 'portcullis'),
                default => __('They sign you in if you lose your phone. Each one works once. They will not be shown again.', 'portcullis'),
            }).'</p>'
            .'<ul id="portcullis_codes" data-codes="'.esc_attr($text).'" style="list-style:none;margin:12px 0;text-align:center;line-height:1.8">'.$list.'</ul>'
            .'<p style="margin-bottom:16px"><button type="button" id="portcullis_copy" class="button" hidden>'.esc_html__('Copy', 'portcullis').'</button> '
            // Not esc_url(), which drops data: addresses; the content is encoded.
            .'<a class="button" download="recovery-codes.txt" href="data:text/plain;charset=utf-8,'.esc_attr(rawurlencode($text)).'">'.esc_html__('Download', 'portcullis').'</a></p>'
            .$end)
            .'<script>(function(){var b=document.getElementById("portcullis_copy"),l=document.getElementById("portcullis_codes");if(!navigator.clipboard){return;}b.hidden=false;b.addEventListener("click",function(){navigator.clipboard.writeText(l.dataset.codes);});})();</script>';
    }

    /**
     * Adds a passkey: the browser asks the person, then the page posts its answer.
     *
     * Needs JavaScript and a browser that knows passkeys; the page says so
     * otherwise. The options are escaped for a script element.
     *
     * @param  array<string, mixed>  $options  What `navigator.credentials.create()` is given.
     */
    public function passkey(string $action, string $hidden, array $options): string
    {
        return '<form id="portcullis_passkey_form" data-ceremony="create" action="'.esc_url($action).'" method="post">'.$hidden
            .'<input type="hidden" name="portcullis_do" value="passkey_confirm">'
            .'<input type="hidden" name="portcullis_passkey" value="">'
            .self::HEADING.esc_html__('Add a passkey', 'portcullis').'</h2>'
            .'<p style="margin-bottom:16px">'.esc_html__('Your browser will ask you to create a passkey on this device, or on your phone or a security key. You will confirm it with your fingerprint, face or PIN.', 'portcullis').'</p>'
            .'<p><label for="portcullis_passkey_name">'.esc_html__('Name of this passkey (optional)', 'portcullis').'</label>'
            .'<input type="text" name="portcullis_passkey_name" id="portcullis_passkey_name" class="input" maxlength="'.Passkey::NAME_LENGTH.'" autocomplete="off" placeholder="'.esc_attr__('My laptop', 'portcullis').'"></p>'
            .'<p id="portcullis_passkey_status" role="status" hidden'
            .' data-waiting="'.esc_attr__('Follow the instructions of your browser.', 'portcullis').'"'
            .' data-cancelled="'.esc_attr__('No passkey was created. Try again when you are ready.', 'portcullis').'"'
            .' data-known="'.esc_attr__('This device already holds a passkey of your account.', 'portcullis').'"'
            .' data-unsupported="'.esc_attr__('This browser cannot create passkeys. Use a recent browser.', 'portcullis').'"></p>'
            .'<noscript><p>'.esc_html__('Creating a passkey needs JavaScript.', 'portcullis').'</p></noscript>'
            .'<button type="button" id="portcullis_passkey_start" class="button button-primary button-large"'.self::WIDE.' hidden>'.esc_html__('Create the passkey', 'portcullis').'</button>'
            .'</form>'
            .'<script type="application/json" id="portcullis_passkey_options">'.wp_json_encode($options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES).'</script>'
            .'<script>'.file_get_contents($this->passkeyScript).'</script>';
    }

    /**
     * Lets a passkey confirm a change in the form it is put in, in place of a code.
     *
     * The form carries `data-ceremony="confirm"`: an action sent with the code
     * field empty asks the browser for a passkey first, then posts the same
     * action with the answer. Without JavaScript or passkeys, the code is
     * asked for as before.
     *
     * @param  array<string, mixed>  $options  What `navigator.credentials.get()` is given.
     */
    public function passkeyConfirmation(array $options): string
    {
        return '<input type="hidden" name="portcullis_passkey" value="">'
            .'<p id="portcullis_passkey_status" role="status" hidden style="margin-bottom:8px"'
            .' data-waiting="'.esc_attr__('Follow the instructions of your browser.', 'portcullis').'"'
            .' data-cancelled="'.esc_attr__('No passkey was used. Try again, or type a code.', 'portcullis').'"'
            .' data-unsupported="'.esc_attr__('This browser cannot use passkeys. Type a code instead.', 'portcullis').'"></p>'
            .'<script type="application/json" id="portcullis_passkey_options">'.wp_json_encode($options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES).'</script>'
            .'<script>'.file_get_contents($this->passkeyScript).'</script>';
    }

    /**
     * The codes cannot be shown twice: only the way on remains.
     */
    public function done(string $action, string $hidden): string
    {
        return $this->form($action, $hidden, self::HEADING.esc_html__('Your account is protected', 'portcullis').'</h2>'
            .'<p style="margin-bottom:16px">'.esc_html__('Your recovery codes were shown once. If you did not save them, create new ones from your account security screen.', 'portcullis').'</p>'
            .'<button type="submit" name="portcullis_do" value="finish" class="button button-primary button-large"'.self::WIDE.'>'.esc_html__('Finish', 'portcullis').'</button>');
    }

    private function form(string $action, string $hidden, string $body): string
    {
        return '<form id="loginform" action="'.esc_url($action).'" method="post">'.$hidden.$body.'</form>';
    }

    private function progress(int $step): string
    {
        $bars = '';

        for ($bar = 1; $bar <= 3; $bar++) {
            $bars .= '<span style="display:inline-block;width:32px;height:4px;margin-right:6px;border-radius:2px;background:'.($bar <= $step ? '#3858e9' : '#dcdcde').'"></span>';
        }

        /* translators: %d: number of the current step */
        return '<p role="img" aria-label="'.esc_attr(sprintf(__('Step %d of 3', 'portcullis'), $step)).'" style="margin-bottom:12px">'.$bars.'</p>';
    }

    /**
     * Inlined: the package usually sits outside the web root, and the key must
     * not travel to a service that would draw it.
     */
    private function drawQr(): string
    {
        return '<script>'.file_get_contents($this->script)
            .'(function(){var e=document.getElementById("portcullis_qr"),q=qrcode(0,"M");q.addData(e.dataset.uri);q.make();e.innerHTML=q.createSvgTag({scalable:true,margin:0});})();</script>';
    }
}
