<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\EnrolmentForms;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorForm;
use Pollora\Portcullis\Domain\Model\TotpSecret;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

// The markup is what a user is guided by: any change to it is reviewed through
// the snapshot.

const MARKUP_ACTION = 'https://example.test/wp-login.php?action=portcullis_2fa';

const MARKUP_HIDDEN = '<input type="hidden" name="portcullis_proof" value="proof">';

it('draws the code screen', function (bool $recovery): void {
    $html = (new SecondFactorForm)->render(MARKUP_ACTION, MARKUP_ACTION.'&mode=other', 'https://example.test/wp-login.php', 'a"proof', $recovery, 'Bee <Co>');

    expect($html)->toMatchSnapshot();
})->with([[false], [true]]);

it('draws the introduction of the setup', function (?int $daysLeft): void {
    expect((new EnrolmentForms)->intro(MARKUP_ACTION, MARKUP_HIDDEN, $daysLeft))->toMatchSnapshot();
})->with([[null], [1], [14]]);

it('names the passkey in the introduction only when one can be chosen', function (): void {
    $app = '<p style="margin-bottom:16px">Your account needs a second check at sign-in. It takes about 2 minutes, with an authenticator app on your phone (Google Authenticator, 1Password, Bitwarden…).</p>';
    $both = '<p style="margin-bottom:16px">Your account needs a second check at sign-in. It takes about 2 minutes, with an authenticator app on your phone (Google Authenticator, 1Password, Bitwarden…), or with a passkey.</p>';

    $alone = (new EnrolmentForms)->intro(MARKUP_ACTION, MARKUP_HIDDEN, null);

    expect($alone)->toContain($app)
        ->and($alone)->not->toContain('passkey')
        ->and((new EnrolmentForms)->intro(MARKUP_ACTION, MARKUP_HIDDEN, 3, passkey: true))
        ->toContain(str_replace('passkey.</p>', 'passkey. You have 3 days left.</p>', $both))
        ->toContain('value="passkey_start"');
});

it('draws the introduction of the setup with every way to choose', function (): void {
    expect((new EnrolmentForms)->intro(MARKUP_ACTION, MARKUP_HIDDEN, 2, true, ['sms' => 'SMS', 'key' => 'A <key>'], true))->toMatchSnapshot();
});

it('hands the options of a passkey confirmation to the script, safe inside the page', function (): void {
    $script = tempnam(sys_get_temp_dir(), 'portcullis-passkey');
    file_put_contents($script, '/* passkey */');

    $html = (new EnrolmentForms(passkeyScript: $script))->passkeyConfirmation(['rpId' => 'example.test', 'note' => '</script>&']);
    unlink($script);

    expect($html)->toBe('<input type="hidden" name="portcullis_passkey" value="">'
        .'<p id="portcullis_passkey_status" role="status" hidden style="margin-bottom:8px" data-waiting="Follow the instructions of your browser." data-cancelled="No passkey was used. Try again, or type a code." data-unsupported="This browser cannot use passkeys. Type a code instead."></p>'
        .'<script type="application/json" id="portcullis_passkey_options">{"rpId":"example.test","note":"\\u003C/script\\u003E\\u0026"}</script>'
        .'<script>/* passkey */</script>');
});

it('offers to trust the browser for a single day', function (): void {
    expect((new SecondFactorForm)->render(MARKUP_ACTION, null, 'https://example.test/wp-login.php', 'proof', false, 'Bee', trustDays: 1))
        ->toContain('<p style="margin-bottom:16px"><label><input type="checkbox" name="portcullis_trust" value="1"> Do not ask again on this browser for 1 day</label></p>');
});

it('draws the passkey button of the code screen, its options safe inside the page', function (): void {
    $script = tempnam(sys_get_temp_dir(), 'portcullis-passkey');
    file_put_contents($script, '/* passkey */');

    $html = (new SecondFactorForm($script))->passkey(MARKUP_ACTION, 'proof', ['note' => '</script>&'], true);
    unlink($script);

    expect($html)->toBe('<form id="portcullis_passkey_form" data-ceremony="get" data-first action="https://example.test/wp-login.php?action=portcullis_2fa" method="post">'
        .'<input type="hidden" name="portcullis_proof" value="proof"><input type="hidden" name="portcullis_do" value="passkey"><input type="hidden" name="portcullis_passkey" value="">'
        .'<p id="portcullis_passkey_status" role="status" hidden style="margin-bottom:8px" data-waiting="Follow the instructions of your browser." data-cancelled="No passkey was used. Try again, or type a recovery code." data-unsupported="This browser cannot use passkeys. Type a recovery code instead."></p>'
        .'<button type="button" id="portcullis_passkey_start" class="button button-primary button-large" style="width:100%" hidden>Use a passkey</button></form>'
        .'<script type="application/json" id="portcullis_passkey_options">{"note":"\\u003C/script\\u003E\\u0026"}</script>'
        .'<script>/* passkey */</script>');
});

it('draws the scan step, with the library inlined', function (): void {
    $script = tempnam(sys_get_temp_dir(), 'portcullis-qr');
    file_put_contents($script, '/* qr library */');

    $html = (new EnrolmentForms($script))->scan(MARKUP_ACTION, MARKUP_HIDDEN, TotpSecret::fromBytes('12345678901234567890'), 'otpauth://totp/Bee:ada?secret=KEY&issuer=Bee');
    unlink($script);

    expect($html)->toMatchSnapshot();
});

it('ships the library the scan step inlines', function (): void {
    $html = (new EnrolmentForms)->scan(MARKUP_ACTION, MARKUP_HIDDEN, TotpSecret::fromBytes('12345678901234567890'), 'otpauth://totp/x');

    expect($html)->toContain('Kazuhiko Arase');
});

it('draws the recovery codes', function (?string $backUrl): void {
    $html = (new EnrolmentForms)->codes(MARKUP_ACTION, MARKUP_HIDDEN, ['AAAA-BBBB-CCCC-DDDD', 'EEEE-FFFF-GGGG-HHHH'], $backUrl);

    expect($html)->toMatchSnapshot();
})->with([[null], ['https://example.test/wp-admin/profile.php']]);

it('draws the way on when the codes are gone', function (): void {
    expect((new EnrolmentForms)->done(MARKUP_ACTION, MARKUP_HIDDEN))->toMatchSnapshot();
});
