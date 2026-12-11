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
