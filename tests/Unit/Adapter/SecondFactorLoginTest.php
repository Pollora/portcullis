<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\EnrolmentForms;
use Pollora\Portcullis\Adapter\In\WordPress\LoginPage;
use Pollora\Portcullis\Adapter\In\WordPress\OpenSessionGuard;
use Pollora\Portcullis\Adapter\In\WordPress\PasswordlessHealth;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorForm;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorLoginGate;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorScreen;
use Pollora\Portcullis\Adapter\In\WordPress\SecurityScreen;
use Pollora\Portcullis\Adapter\In\WordPress\SessionGrant;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\AccountFactors;
use Pollora\Portcullis\Application\Service\ActivateTotp;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\EnrolAuthenticator;
use Pollora\Portcullis\Application\Service\EnrolEmail;
use Pollora\Portcullis\Application\Service\EnrolFirstPasskey;
use Pollora\Portcullis\Application\Service\EnrolMethod;
use Pollora\Portcullis\Application\Service\EnrolPasskey;
use Pollora\Portcullis\Application\Service\GenerateRecoveryCodes;
use Pollora\Portcullis\Application\Service\KeepPasskeysOnly;
use Pollora\Portcullis\Application\Service\PasskeyChallenges;
use Pollora\Portcullis\Application\Service\PasswordlessFromPolicy;
use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Application\Service\RemoveSecondFactor;
use Pollora\Portcullis\Application\Service\RenewRecoveryCodes;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\SignInWithPasskey;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Domain\Model\Totp;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;
use Pollora\Portcullis\Tests\Support\ExplodingAttemptStore;
use Pollora\Portcullis\Tests\Support\FakeLoginStep;
use Pollora\Portcullis\Tests\Support\FakeSecondFactorMethod;
use Pollora\Portcullis\Tests\Support\FixedPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemoryPendingLoginStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\RecordingMailbox;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\ResponseSent;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;
use Pollora\Portcullis\Tests\Support\Wp;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

const LOGIN_SECRET = 'a-secret-long-enough-for-the-login-step';

beforeEach(function (): void {
    $_ENV['PORTCULLIS_2FA'] = 'true';
    $_REQUEST = $_POST = $_GET = [];

    $this->clock = new FrozenClock;
    $this->factors = new InMemorySecondFactorStore;
    $this->logins = new InMemoryPendingLoginStore;
    $this->step = new FakeLoginStep;
    $this->events = new RecordingSecondFactorEvents;
    $this->mailbox = new RecordingMailbox;
    $this->secret = TotpSecret::fromBytes('12345678901234567890');
    $cipher = new SodiumSecretCipher(LOGIN_SECRET);
    $hooks = new WordPressHookRegistrar;
    $this->pending = new PendingLogins($this->logins, $this->clock);

    $requirement = new SecondFactorRequirement(new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings]), $this->factors, $this->clock);
    $codes = new GenerateRecoveryCodes($this->factors, new WordPressRecoveryCodeHasher);
    $enrol = new EnrolAuthenticator($this->factors, $cipher, new ActivateTotp($this->factors, $cipher, $this->clock), $codes, $this->events);
    $this->enrol = $enrol;
    $page = new LoginPage($this->step);
    $browsers = new TrustedBrowsers($this->factors, $policy = new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings]), $this->clock, new PasswordlessFromPolicy($policy), $this->factors);
    $this->browsers = $browsers;
    $this->gate = new SecondFactorLoginGate($requirement, $this->pending, $this->step, $this->clock, $hooks, $browsers);
    $this->gate->register();
    $this->guard = new OpenSessionGuard($requirement, $hooks);
    $this->guard->register();
    // The next sign-on is another request: a gate holding nothing yet.
    $this->nextRequest = function () use ($requirement, $browsers, $hooks): void {
        unset(Wp::$hooks['authenticate']);
        (new SecondFactorLoginGate($requirement, $this->pending, $this->step, $this->clock, $hooks, $browsers))->register();
    };

    $this->passkeyVerifier = new ScriptedPasskeyVerifier(new Passkey('credential', 'cose', 0, 'ignored', '', 0, null, ['internal']));
    $this->offerLayer = new class implements TwoFactorSettingsLayerPort
    {
        /** @var array<string, mixed> */
        public array $values = ['enabled' => true];

        public function source(): SettingSource
        {
            return SettingSource::Database;
        }

        /**
         * @return array<string, mixed>
         */
        public function section(): array
        {
            return $this->values;
        }
    };
    $this->relyingParty = new FixedPasskeyRelyingParty;
    $challenges = new PasskeyChallenges($this->factors, $this->clock);
    $passkeys = new EnrolPasskey($this->factors, $this->passkeyVerifier, $challenges, $this->clock, $browsers, $this->events);
    $signInWithPasskey = new SignInWithPasskey($this->factors, $this->passkeyVerifier, $challenges, $this->clock);
    $standing = new AccountFactors($this->factors, $this->factors);
    $keepPasskeys = new KeepPasskeysOnly($this->factors, $standing, $this->factors, $this->events, new FilteredSecondFactorMethods(new WordPressHookRegistrar), new RenewRecoveryCodes($codes, $this->events));
    $firstPasskey = new EnrolFirstPasskey($passkeys, $codes, $this->factors);

    // Bare: built as a site would without the passkey services, which are optional.
    $this->screenCountingIn = function (AttemptStorePort $attempts, bool $bare = false) use ($requirement, $cipher, $enrol, $codes, $page, $hooks, $browsers, $passkeys, $signInWithPasskey, $standing, $keepPasskeys, $firstPasskey): SecondFactorScreen {
        if ($bare) {
            $passkeys = $signInWithPasskey = $standing = $keepPasskeys = $firstPasskey = null;
        }

        $relyingParty = $bare ? null : $this->relyingParty;
        $emails = new EmailCodes($this->factors, new WordPressRecoveryCodeHasher, $this->mailbox, $this->clock);
        $verify = new VerifySecondFactor($this->factors, $cipher, new WordPressRecoveryCodeHasher, $attempts, new DeriveSubjects(LOGIN_SECRET), $this->clock, $this->events, $emails, new FilteredSecondFactorMethods(new WordPressHookRegistrar));
        (new SecurityScreen($requirement, $this->factors, $verify, $enrol, new RenewRecoveryCodes($codes, $this->events), new RemoveSecondFactor($this->factors, $this->events, new FilteredSecondFactorMethods(new WordPressHookRegistrar)), new EnrolmentForms, $page, $this->step, $hooks, $emails, new EnrolEmail($this->factors, $emails, $codes, $this->events), $browsers, new FilteredSecondFactorMethods(new WordPressHookRegistrar), new EnrolMethod($this->factors, new FilteredSecondFactorMethods(new WordPressHookRegistrar), $codes, $this->events, new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings])), $passkeys, $relyingParty, $signInWithPasskey, $standing, $keepPasskeys, $firstPasskey, new ReviewPasswordless(new ResolveTwoFactorPolicy([$this->offerLayer]), $this->passkeyVerifier, $this->relyingParty)))->register();

        return new SecondFactorScreen($this->pending, $requirement, $verify, $enrol, $this->step, new SecondFactorForm, new EnrolmentForms, new SessionGrant($this->pending, $this->step, $page, $hooks), $page, $hooks, $this->factors, $emails, new EnrolEmail($this->factors, $emails, $codes, $this->events), $browsers, new FilteredSecondFactorMethods(new WordPressHookRegistrar), new EnrolMethod($this->factors, new FilteredSecondFactorMethods(new WordPressHookRegistrar), $codes, $this->events, new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings])), $signInWithPasskey, $relyingParty, $standing, $firstPasskey);
    };
    ($this->screenCountingIn)(new InMemoryAttemptStore)->register();

    $this->user = new WP_User(7, 'ada');
    $this->user->user_pass = 'hash-of-the-password';
    Wp::$usersById[7] = $this->user;
    Login::$editors = ['ada'];

    // Enrolled one period ago, so that the current code is still unused.
    (new ActivateTotp($this->factors, $cipher, $this->clock))->activate(7, $this->secret, Totp::codeAt($this->secret, intdiv($this->clock->now(), 30) - 1));
});

afterEach(function (): void {
    unset($_ENV['PORTCULLIS_2FA'], $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'], $_ENV['PORTCULLIS_2FA_GRACE_DAYS'], $_ENV['PORTCULLIS_2FA_METHODS'], $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'], $_ENV['PORTCULLIS_PASSWORDLESS']);
    $_REQUEST = $_POST = $_GET = [];
});

/**
 * What wp_signon() does with a correct password.
 */
function signOn(WP_User $user, bool $remember = false, string $password = 'correct horse'): mixed
{
    $result = apply_filters('authenticate', $user, $user->user_login, $password);

    if (! $result instanceof WP_User) {
        return $result;
    }

    wp_set_auth_cookie($result->ID, $remember);

    try {
        do_action('wp_login', $result->user_login, $result);
    } catch (ResponseSent) {
    }

    return $result;
}

/**
 * Loads the code screen, as `wp-login.php?action=portcullis_2fa` does.
 *
 * @return string What the screen printed.
 */
function codeScreen(?string $code = null, ?string $token = null): string
{
    $_POST = $code === null ? [] : ['portcullis_code' => $code, 'portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $token)];
    // Another request: what the password step held in memory is gone.
    unset(Wp::$hooks['send_auth_cookies'], Wp::$hooks['set_auth_cookie'], Wp::$hooks['wp_login'][2]);
    ob_start();

    try {
        do_action('login_form_portcullis_2fa');
    } catch (ResponseSent) {
    }

    return (string) ob_get_clean();
}

it('grants nothing after the password of an enrolled account', function (): void {
    signOn($this->user);

    expect(Login::$cookies)->toBe([])
        ->and(Login::$sessions)->toBe([])
        ->and($this->step->cookie)->toMatch('/^[0-9a-f]{64}$/D')
        ->and($this->step->sentTo)->toBe('https://example.test/wp/wp-login.php?action=portcullis_2fa')
        ->and(array_keys($this->logins->logins))->toBe([hash('sha256', (string) $this->step->cookie)]);
});

it('stops other login listeners from seeing a session that does not exist yet', function (): void {
    $seen = 0;
    add_action('wp_login', function () use (&$seen): void {
        $seen++;
    });

    signOn($this->user);

    expect($seen)->toBe(0);
});

it('leaves the sign-on alone', function (Closure $arrange): void {
    $arrange->call($this);

    signOn($this->user);

    expect(Login::$cookies)->toBe([[7, false]])->and($this->step->cookie)->toBeNull();
})->with([
    'for an account without a second factor' => [function (): void {
        $this->factors->forget(7);
    }],
    'when two-factor authentication is switched off' => [function (): void {
        $_ENV['PORTCULLIS_2FA'] = 'false';
    }],
    'when it was never switched on' => [function (): void {
        unset($_ENV['PORTCULLIS_2FA']);
    }],
    'after its application password' => [function (): void {
        add_filter('authenticate', function (mixed $user): mixed {
            do_action('application_password_did_authenticate', $this->user, []);

            return $user;
        }, 20);
    }],
    'for the user already signed in with their second factor' => [function (): void {
        signedInWith(['portcullis_second_factor' => true]);
    }],
]);

/**
 * The request carries a session of account 7, holding what was attached to it.
 *
 * @param  array<string, mixed>  $session
 */
function signedInWith(array $session): void
{
    Login::$currentUser = 7;
    Login::$sessions = ['token-of-this-session'];
    Login::$sessionData = ['token-of-this-session' => $session];
}

it('asks the second step of who is signed in without having passed it', function (Closure $arrange): void {
    $arrange();

    signOn($this->user, remember: true);

    expect(Login::$cookies)->toBe([])
        ->and($this->step->cookie)->not->toBeNull();
})->with([
    'with the password alone' => [function (): void {
        signedInWith([]);
    }],
    'with a mark that is not the one' => [function (): void {
        signedInWith(['portcullis_second_factor' => 'yes']);
    }],
    'with a session that no longer exists' => [function (): void {
        signedInWith(['portcullis_second_factor' => true]);
        Login::$sessionToken = 'another-token';
    }],
]);

it('asks for the setup a signed-in account owes, rather than renewing its session', function (): void {
    mustEnrol($this->user, $this->factors, '0');
    signedInWith([]);

    signOn($this->user, remember: true);

    expect(Login::$cookies)->toBe([])
        ->and(wizard($this->step, ''))->toContain('Protect your account');
});

it('marks the session opened after the second factor, and only that one', function (): void {
    signOn($this->user);
    codeScreen(Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)), (string) $this->step->cookie);
    wp_set_auth_cookie(8);

    expect(Login::$sessionData)->toBe(['session-1' => ['portcullis_second_factor' => true], 'session-2' => []]);

    // Signing in again from that session asks nothing more.
    Login::$sessionToken = 'session-1';
    ($this->nextRequest)();
    signOn($this->user, remember: true);

    expect(Login::$cookies)->toContain([7, true])->and(Login::$sessions)->toHaveCount(3);
});

it('marks the session a trusted browser opens', function (): void {
    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
    signOnAndTrust($this->user, $this->step, Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)));
    $this->clock->advance(86400);
    ($this->nextRequest)();
    Login::$sessions = [];
    Login::$sessionData = [];

    signOn($this->user);

    expect(Login::$sessionData)->toBe(['session-1' => ['portcullis_second_factor' => true]]);
});

it('marks the session opened once a second factor is set up', function (): void {
    mustEnrol($this->user, $this->factors, '0');
    signOn($this->user);
    wizard($this->step, 'start');
    wizard($this->step, 'confirm', Totp::codeAt($this->enrol->key(7, (string) $this->step->cookie), intdiv($this->clock->now(), 30)));

    wizard($this->step, 'finish');

    expect(Login::$currentUser)->toBe(7)
        ->and(Login::$sessionData)->toBe(['session-1' => ['portcullis_second_factor' => true]]);
});

it('does not mark the session of an account that put its setup off', function (): void {
    mustEnrol($this->user, $this->factors);
    signOn($this->user);

    wizard($this->step, 'later');

    expect(Login::$currentUser)->toBe(7)
        ->and(Login::$sessionData)->toBe(['session-1' => []]);
});

it('ignores a session being read again, without a password', function (): void {
    signOn($this->user, password: '');

    expect(Login::$cookies)->toBe([[7, false]]);
});

it('does not stand in the way of a failed password', function (): void {
    $error = new WP_Error('incorrect_password', 'no');

    expect(apply_filters('authenticate', $error, 'ada', 'wrong'))->toBe($error);
});

it('holds the cookie of that account only', function (): void {
    apply_filters('authenticate', $this->user, 'ada', 'correct horse');

    wp_set_auth_cookie(8);
    wp_set_auth_cookie(7);

    expect(Login::$cookies)->toBe([[8, false]])->and(Login::$sessions)->toBe(['session-1']);
});

it('ignores the login of someone else', function (): void {
    apply_filters('authenticate', $this->user, 'ada', 'correct horse');

    do_action('wp_login', 'bob', new WP_User(8, 'bob'));

    expect($this->step->cookie)->toBeNull();
});

it('refuses the password where no screen can be shown', function (): void {
    Login::$ajax = true;

    expect(errorOf(signOn($this->user))->get_error_code())->toBe('portcullis_second_factor_required')
        ->and(Login::$cookies)->toBe([]);
});

it('refuses the password alone of an account protected by a passkey alone', function (): void {
    $this->factors->forget(7);
    $this->factors->addPasskey(7, new Passkey('only', 'cose', 0, 'example.test', 'Phone', 0));
    Login::$ajax = true;

    expect(errorOf(signOn($this->user))->get_error_code())->toBe('portcullis_second_factor_required')
        ->and(Login::$cookies)->toBe([]);
});

it('remembers what the form asked for', function (): void {
    $_REQUEST = ['redirect_to' => 'https://example.test/shop/', 'interim-login' => '1'];

    signOn($this->user, remember: true);
    $login = $this->pending->find((string) $this->step->cookie);

    expect($login?->remember)->toBeTrue()
        ->and($login?->interim)->toBeTrue()
        ->and($login?->redirectTo)->toBe('https://example.test/shop/')
        ->and($login?->expiresAt)->toBe($this->clock->now() + 600);
});

it('goes back to the page of a front-end form', function (string|false $referer, string $expected): void {
    Login::$referer = $referer;

    signOn($this->user);

    expect($this->pending->find((string) $this->step->cookie)?->redirectTo)->toBe($expected);
})->with([
    ['https://example.test/my-account/', 'https://example.test/my-account/'],
    ['https://example.test/wp/wp-login.php', ''],
    'the login screen under another query' => ['https://example.test/wp/wp-login.php?loggedout=true', ''],
    [false, ''],
]);

it('survives a password hash that WordPress rewrote during the sign-on', function (): void {
    // wp_authenticate_username_password() rehashes, and keeps the old hash on the object.
    $signedOn = new WP_User(7, 'ada');
    $signedOn->user_pass = 'hash-of-the-password';
    $this->user->user_pass = 'new-hash-of-the-same-password';

    signOn($signedOn);

    expect(codeScreen())->toContain('portcullis_code');
});

it('shows one field and a way to use a recovery code', function (): void {
    signOn($this->user);

    $html = codeScreen();

    expect($html)->toContain('name="portcullis_code"')
        ->toContain('autocomplete="one-time-code"')
        ->toContain('action=portcullis_2fa&amp;mode=recovery')
        ->toContain('Use a recovery code')
        ->toContain('Enter the 6-digit code')
        ->toContain('shown for “Bee &amp; Co”')
        ->and(Login::$screens)->toBe([['Two-factor authentication', '', []]])
        ->and(Login::$cookies)->toBe([]);
});

it('asks for a recovery code on request', function (): void {
    signOn($this->user);
    $_GET = ['mode' => 'recovery'];

    $html = codeScreen();

    expect($html)->toContain('Each code works once')
        ->toContain('Use my authenticator app')
        ->and(str_contains($html, 'one-time-code'))->toBeFalse();
});

it('grants the session on the right code, once', function (): void {
    $logins = 0;
    $_REQUEST = ['redirect_to' => 'https://example.test/shop/'];
    signOn($this->user, remember: true);
    add_action('wp_login', function () use (&$logins): void {
        $logins++;
    });
    $token = (string) $this->step->cookie;

    codeScreen(Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)), $token);

    expect(Login::$sessions)->toHaveCount(1)
        ->and(Login::$currentUser)->toBe(7)
        ->and($logins)->toBe(1)
        ->and($this->step->sentTo)->toBe('https://example.test/shop/')
        ->and($this->step->cookie)->toBeNull()
        ->and($this->logins->logins)->toBe([]);
});

it('accepts a recovery code', function (): void {
    $codes = (new GenerateRecoveryCodes($this->factors, new WordPressRecoveryCodeHasher))->generate(7);
    signOn($this->user);

    codeScreen($codes[0], (string) $this->step->cookie);

    expect(Login::$currentUser)->toBe(7);
});

it('says so when the code is wrong, and grants nothing', function (): void {
    signOn($this->user);

    codeScreen('abc', (string) $this->step->cookie);

    expect(Login::$screens[0][2])->toBe(['portcullis_rejected'])->and(Login::$currentUser)->toBe(0);
});

it('stops checking after too many wrong codes', function (): void {
    signOn($this->user);

    foreach (range(1, 6) as $ignored) {
        codeScreen('abc', (string) $this->step->cookie);
    }

    expect(Login::$screens[5][2])->toBe(['portcullis_locked_out'])->and(Wp::$statuses)->toBe([429]);
});

it('checks nothing posted without the proof of the pending sign-on', function (): void {
    signOn($this->user);

    codeScreen(Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)), 'another-token');

    expect(Login::$currentUser)->toBe(0)->and(Login::$screens[0][2])->toBe([]);
});

it('sends back to the password when the pending sign-on is not usable', function (Closure $arrange): void {
    signOn($this->user);
    $arrange->call($this);
    $this->step->sentTo = null;

    codeScreen();

    expect($this->step->sentTo)->toBe('https://example.test/wp/wp-login.php')
        ->and($this->step->cookie)->toBeNull()
        ->and(Login::$screens)->toBe([]);
})->with([
    'no token' => [function (): void {
        $this->step->cookie = null;
    }],
    'unknown token' => [function (): void {
        $this->step->cookie = str_repeat('0', 64);
    }],
    'expired' => [function (): void {
        $this->clock->advance(600);
    }],
    'account removed' => [function (): void {
        Wp::$usersById = [];
    }],
    'password changed' => [function (): void {
        $this->user->user_pass = 'another-hash';
    }],
]);

it('points at recovery codes when the authenticator key cannot be read', function (): void {
    $this->factors->saveTotp(7, 'v1:AAAA', 1);
    signOn($this->user);

    $html = codeScreen('123456', (string) $this->step->cookie);

    expect(Login::$screens[0][2])->toBe(['portcullis_unreadable'])
        ->and($html)->toContain('Each code works once');
});

it('closes the session-expired overlay after the code', function (): void {
    $_REQUEST = ['interim-login' => '1'];
    signOn($this->user);
    $this->step->sentTo = null;

    $html = codeScreen(Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)), (string) $this->step->cookie);

    expect($GLOBALS['interim_login'])->toBe('success')
        ->and(Login::$screens[0][1])->toContain('logged in successfully')
        ->and($html)->toContain('</body>')
        ->and($this->step->stopped)->toBeTrue()
        ->and($this->step->sentTo)->toBeNull();
});

it('lands where WordPress would', function (string $requested, array $editors, array $readers, string $expected): void {
    Login::$editors = array_values($editors);
    Login::$readers = array_values($readers);
    $_REQUEST = ['redirect_to' => $requested];
    signOn($this->user);

    codeScreen(Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)), (string) $this->step->cookie);

    expect($this->step->sentTo)->toBe($expected);
})->with([
    'a foreign address is refused' => ['https://evil.test/', ['ada'], ['ada'], 'https://example.test/wp/wp-admin'],
    'a reader goes to the profile' => ['', [], ['ada'], 'https://example.test/wp/wp-admin/profile.php'],
    'no capability goes home' => ['', [], [], 'https://example.test'],
]);

it('refuses rather than lets through when attempts cannot be counted', function (): void {
    signOn($this->user);
    unset(Wp::$hooks['login_form_portcullis_2fa']);
    ($this->screenCountingIn)(new ExplodingAttemptStore)->register();
    $log = (string) tempnam(sys_get_temp_dir(), 'portcullis');
    ini_set('error_log', $log);

    codeScreen(Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)), (string) $this->step->cookie);

    expect(Login::$screens[0][2])->toBe(['portcullis_unavailable'])
        ->and(Login::$currentUser)->toBe(0)
        ->and((string) file_get_contents($log))->toContain('second factor not checked');

    unlink($log);
});

it('grants nothing to a second request racing on the same sign-on', function (): void {
    signOn($this->user);
    $token = (string) $this->step->cookie;
    // The other request closes the sign-on while this one is checking its code.
    $this->logins->beforeDelete = fn (): mixed => $this->logins->logins = [];

    codeScreen(Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)), $token);

    expect(Login::$currentUser)->toBe(0)->and($this->step->sentTo)->toBe('https://example.test/wp/wp-login.php');
});

it('follows the redirect field of a front-end form', function (): void {
    Login::$referer = 'https://example.test/my-account/';
    $_REQUEST = ['redirect' => 'https://example.test/checkout/'];

    signOn($this->user);

    expect($this->pending->find((string) $this->step->cookie)?->redirectTo)->toBe('https://example.test/checkout/');
});

it('does not send back to the login screen served from its secret address', function (): void {
    add_filter('login_url', fn (): string => 'https://example.test/porte');
    Login::$referer = 'https://example.test/porte/';

    signOn($this->user);

    expect($this->pending->find((string) $this->step->cookie)?->redirectTo)->toBe('');
});

/**
 * Posts to a screen in a request of its own.
 *
 * @param  array<string, string>  $post
 */
function post(string $action, array $post): string
{
    unset(Wp::$hooks['send_auth_cookies'], Wp::$hooks['set_auth_cookie'], Wp::$hooks['wp_login'][2]);
    $_POST = $post;
    ob_start();

    try {
        do_action('login_form_'.$action);
    } catch (ResponseSent) {
    }

    return (string) ob_get_clean();
}

function wizard(FakeLoginStep $step, string $do, string $code = ''): string
{
    return post('portcullis_2fa', ['portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $step->cookie), 'portcullis_do' => $do, 'portcullis_code' => $code]);
}

function mustEnrol(WP_User $user, InMemorySecondFactorStore $factors, string $graceDays = '14'): void
{
    $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = 'editor, administrator';
    $_ENV['PORTCULLIS_2FA_GRACE_DAYS'] = $graceDays;
    $user->roles = ['administrator'];
    $factors->forget($user->ID);
}

it('offers a required account to set up now or later, while its grace lasts', function (): void {
    mustEnrol($this->user, $this->factors);
    signOn($this->user);

    $html = wizard($this->step, '');

    expect(Login::$cookies)->toBe([])
        ->and($html)->toContain('Protect your account')->toContain('You have 14 days left.')->toContain('value="later"')
        ->and($this->factors->graceStartedAt(7))->toBe($this->clock->now());

    wizard($this->step, 'later');

    expect(Login::$currentUser)->toBe(7);
});

it('cannot be put off once the grace is over', function (): void {
    mustEnrol($this->user, $this->factors, '0');
    signOn($this->user);

    $html = wizard($this->step, 'later');

    expect(Login::$currentUser)->toBe(0)
        ->and($html)->toContain('Protect your account')
        ->and(str_contains($html, 'value="later"'))->toBeFalse();
});

it('lets a script sign in during the grace, not after', function (string $graceDays, bool $accepted): void {
    mustEnrol($this->user, $this->factors, $graceDays);
    Login::$ajax = true;

    expect(apply_filters('authenticate', $this->user, 'ada', 'correct horse') instanceof WP_User)->toBe($accepted);
})->with([['14', true], ['0', false]]);

/**
 * A later request carrying the session cookie: core accepts the cookie, then
 * asks who the current user is.
 */
function requestWithCookie(int $userId): mixed
{
    cookieAccepted($userId);

    return apply_filters('determine_current_user', $userId);
}

function cookieAccepted(int $userId): void
{
    do_action('auth_cookie_valid', ['username' => 'ada', 'token' => 'session-1'], Wp::$usersById[$userId] ?? new WP_User($userId));
}

it('ends a password-only session once its account must set a second factor up', function (): void {
    $this->factors->forget(7);
    $this->user->roles = ['administrator'];
    signOn($this->user);
    expect(Login::$sessions)->toBe(['session-1']);

    mustEnrol($this->user, $this->factors, '0');

    expect(requestWithCookie(7))->toBe(0)
        ->and(Login::$sessions)->toBe([]);

    // Signing in again leads to the setup.
    ($this->nextRequest)();
    signOn($this->user);

    expect(Login::$cookies)->toBe([[7, false]])
        ->and($this->step->cookie)->not->toBeNull()
        ->and(wizard($this->step, ''))->toContain('Protect your account');
});

it('ends a session put off with "later" once the grace is over', function (): void {
    mustEnrol($this->user, $this->factors);
    signOn($this->user);
    wizard($this->step, 'later');
    expect(Login::$currentUser)->toBe(7);

    $this->clock->advance(14 * 86400 - 1);
    expect(requestWithCookie(7))->toBe(7)->and(Login::$sessions)->not->toBe([]);

    $this->clock->advance(1);
    expect(requestWithCookie(7))->toBe(0)->and(Login::$sessions)->toBe([]);
});

it('starts the grace of an account first met through its session', function (): void {
    $this->factors->forget(7);
    signOn($this->user);
    mustEnrol($this->user, $this->factors);

    expect(requestWithCookie(7))->toBe(7)
        ->and($this->factors->graceStartedAt(7))->toBe($this->clock->now());

    $this->clock->advance(14 * 86400);

    expect(requestWithCookie(7))->toBe(0);
});

it('leaves a session alone', function (Closure $arrange, mixed $found = 7): void {
    mustEnrol($this->user, $this->factors, '0');
    Login::$sessions = ['session-1'];
    $arrange->call($this);

    expect(apply_filters('determine_current_user', $found))->toBe($found)
        ->and(Login::$sessions)->toBe(['session-1']);
})->with([
    'of an account with a second factor' => [function (): void {
        (new ActivateTotp($this->factors, new SodiumSecretCipher(LOGIN_SECRET), $this->clock))->activate(7, $this->secret, Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)));
        cookieAccepted(7);
    }],
    'of an account protected by a passkey alone' => [function (): void {
        $this->factors->addPasskey(7, new Passkey('only', 'cose', 0, 'example.test', 'Phone', 0));
        cookieAccepted(7);
    }],
    'of an account that may still put the setup off' => [function (): void {
        $_ENV['PORTCULLIS_2FA_GRACE_DAYS'] = '14';
        cookieAccepted(7);
    }],
    'of an account no role requires a second factor of' => [function (): void {
        $this->user->roles = ['subscriber'];
        cookieAccepted(7);
    }],
    'when two-factor authentication is switched off' => [function (): void {
        $_ENV['PORTCULLIS_2FA'] = 'false';
        cookieAccepted(7);
    }],
    'not opened by a session cookie, such as an application password' => [function (): void {}],
    'of another account than the cookie' => [function (): void {
        do_action('auth_cookie_valid', ['token' => 'session-1'], new WP_User(8, 'bob'));
    }],
    'whose cookie names no account' => [function (): void {
        do_action('auth_cookie_valid', ['token' => 'session-1'], null);
    }],
    'of an account that no longer exists' => [function (): void {
        cookieAccepted(7);
        unset(Wp::$usersById[7]);
    }],
    'when nobody is signed in' => [function (): void {
        cookieAccepted(7);
    }, 0],
    'when nobody was found yet' => [function (): void {
        cookieAccepted(7);
    }, false],
]);

it('sets the app up before opening the session', function (): void {
    mustEnrol($this->user, $this->factors, '0');
    signOn($this->user);

    $scan = wizard($this->step, 'start');
    $secret = $this->enrol->key(7, (string) $this->step->cookie);

    expect($scan)->toContain('data-uri="otpauth://totp/Bee%20%26%20Co:ada?secret='.$secret->toBase32())
        ->toContain(implode(' ', str_split($secret->toBase32(), 4)))
        ->toContain('var qrcode')
        ->and($this->factors->totpSecret(7))->toBeNull();

    wizard($this->step, 'confirm', 'abc');
    expect(Login::$screens[1][2])->toBe(['portcullis_rejected'])->and($this->factors->totpSecret(7))->toBeNull();

    $codes = wizard($this->step, 'confirm', Totp::codeAt($secret, intdiv($this->clock->now(), 30)));
    expect($codes)->toContain('Keep these recovery codes')->toContain('I have saved them')
        ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10)
        ->and($this->factors->candidate(7))->toBeNull()
        ->and(Login::$currentUser)->toBe(0);

    expect(wizard($this->step, ''))->toContain('Your account is protected')->and(Login::$currentUser)->toBe(0);

    wizard($this->step, 'finish');
    expect(Login::$currentUser)->toBe(7);
});

it('does not let an enrolled account skip its code by asking to finish or put off', function (string $do): void {
    signOn($this->user);

    wizard($this->step, $do);

    expect(Login::$currentUser)->toBe(0);
})->with(['finish', 'later', 'start', 'confirm']);

it('says when no key can be made', function (): void {
    mustEnrol($this->user, $this->factors, '0');
    signOn($this->user);
    $broken = new SodiumSecretCipher(null);
    $enrol = new EnrolAuthenticator($this->factors, $broken, new ActivateTotp($this->factors, $broken, $this->clock), new GenerateRecoveryCodes($this->factors, new WordPressRecoveryCodeHasher), $this->events);

    expect(fn () => $enrol->key(7, 'flow'))->toThrow(MissingEncryptionKeyException::class);
});

it('starts again from a key made under other keys', function (): void {
    $this->factors->saveCandidate(7, 'v1:AAAA');

    expect($this->enrol->key(7, 'flow')->toBase32())->toHaveLength(32)
        ->and($this->factors->candidate(7))->not->toBe('v1:AAAA');
});

/**
 * @param  array<string, string>  $post
 */
function security(array $post = []): string
{
    return post('portcullis_security', $post === [] ? [] : ['_wpnonce' => 'nonce-portcullis_security'] + $post);
}

function signedIn(WP_User $user): void
{
    Wp::$loggedIn = true;
    Login::$currentUser = $user->ID;
    Login::$readers = ['ada'];
    $user->user_pass = wp_hash_password('s3cret');
}

it('sends a visitor to the login screen first', function (): void {
    security();

    expect($this->step->sentTo)->toBe('https://example.test/wp/wp-login.php');
});

it('asks for the password before showing a key', function (): void {
    signedIn($this->user);
    $this->factors->forget(7);

    expect(security())->toContain('portcullis_password');

    $refused = security(['portcullis_do' => 'start', 'portcullis_password' => 'wrong']);
    expect($refused)->toContain('portcullis_password')->and($this->factors->candidate(7))->toBeNull();

    // Without the mark of the password step, confirming shows no key.
    expect(security(['portcullis_do' => 'confirm', 'portcullis_mark' => 'forged', 'portcullis_code' => '000000']))->toContain('portcullis_password');

    $scan = security(['portcullis_do' => 'start', 'portcullis_password' => 's3cret']);
    $secret = $this->enrol->key(7, 'token-of-this-session');
    $mark = wp_hash('7|'.$this->factors->candidate(7), 'nonce');
    expect($scan)->toContain('portcullis_qr')->toContain($mark);

    expect(security(['portcullis_do' => 'confirm', 'portcullis_mark' => $mark, 'portcullis_code' => 'abc']))->toContain('portcullis_qr');

    $done = security(['portcullis_do' => 'confirm', 'portcullis_mark' => $mark, 'portcullis_code' => Totp::codeAt($secret, intdiv($this->clock->now(), 30))]);
    expect($done)->toContain('Keep these recovery codes')->toContain('wp-admin/profile.php')
        ->and($this->factors->totpSecret(7))->not->toBeNull()
        ->and(Login::$sessions)->toBe(['current']);
});

it('ignores a post without its nonce', function (): void {
    signedIn($this->user);
    $this->factors->forget(7);

    post('portcullis_security', ['portcullis_do' => 'start', 'portcullis_password' => 's3cret']);

    expect($this->factors->candidate(7))->toBeNull();
});

it('asks for a code before changing anything', function (): void {
    signedIn($this->user);

    expect(security())->toContain('0 recovery codes left')->toContain('Create new ones')->toContain('value="disable"');

    security(['portcullis_do' => 'disable', 'portcullis_code' => 'abc']);
    expect($this->factors->totpSecret(7))->not->toBeNull();

    $new = security(['portcullis_do' => 'codes', 'portcullis_code' => Totp::codeAt($this->secret, intdiv($this->clock->now(), 30))]);
    expect($new)->toContain('Keep these recovery codes')->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10);

    security(['portcullis_do' => 'disable', 'portcullis_code' => Totp::codeAt($this->secret, intdiv($this->clock->now(), 30) + 1)]);
    expect($this->factors->totpSecret(7))->toBeNull();
});

it('does not turn off a second factor the role requires', function (): void {
    signedIn($this->user);
    $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = 'administrator';
    $this->user->roles = ['administrator'];

    $html = security(['portcullis_do' => 'disable', 'portcullis_code' => Totp::codeAt($this->secret, intdiv($this->clock->now(), 30))]);

    expect($html)->toContain('cannot be turned off')->and($this->factors->totpSecret(7))->not->toBeNull();
});

it('limits wrong answers on the security screen too', function (): void {
    signedIn($this->user);

    foreach (range(1, 6) as $ignored) {
        security(['portcullis_do' => 'codes', 'portcullis_code' => 'abc']);
    }

    expect(Login::$screens[5][2])->toBe(['portcullis_locked_out']);
});

it('links to the security screen from the profile', function (): void {
    ob_start();
    do_action('show_user_profile', $this->user);

    expect((string) ob_get_clean())->toContain('action=portcullis_security');
});

/**
 * The last screen drawn and what it printed, without what changes on every run.
 */
function pinned(string $html): string
{
    $html = (string) preg_replace('#<script>.*?</script>#s', '<script></script>', $html);
    $html = (string) preg_replace('/[A-Z0-9]{4}(-[A-Z0-9]{4}){3}/', 'XXXX-XXXX-XXXX-XXXX', $html);
    $html = (string) preg_replace('/value="[0-9a-f]{64}"/', 'value="HASH"', $html);

    return json_encode(end(Login::$screens), JSON_THROW_ON_ERROR)."\n".$html;
}

it('draws the screens of account security', function (): void {
    signedIn($this->user);
    $this->factors->forget(7);
    $this->factors->saveCandidate(7, (new SodiumSecretCipher(LOGIN_SECRET))->seal(hash('sha256', 'token-of-this-session').':'.$this->secret->toBase32(), 7));

    expect(pinned(security()))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'start', 'portcullis_password' => 'wrong'])))->toMatchSnapshot();

    $scan = security(['portcullis_do' => 'start', 'portcullis_password' => 's3cret']);
    preg_match('/name="portcullis_mark" value="([0-9a-f]+)"/', $scan, $mark);

    expect(pinned($scan))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'confirm', 'portcullis_mark' => $mark[1] ?? '', 'portcullis_code' => '1'])))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'confirm', 'portcullis_mark' => $mark[1] ?? '', 'portcullis_code' => ' '.Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)).' '])))->toMatchSnapshot()
        ->and(pinned(security()))->toMatchSnapshot();

    $this->factors->replaceRecoveryCodes(7, ['a']);

    expect(pinned(security()))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'codes', 'portcullis_code' => 'nope'])))->toMatchSnapshot();
});

it('draws the required and turned-off states of account security', function (): void {
    signedIn($this->user);
    $this->user->roles = ['editor'];
    $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = 'editor';
    $this->factors->replaceRecoveryCodes(7, ['a', 'b', 'c', 'd']);

    expect(pinned(security()))->toMatchSnapshot();

    unset($_ENV['PORTCULLIS_2FA_REQUIRE_ROLES']);
    $code = ' '.Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)).' ';

    expect(pinned(security(['portcullis_do' => 'disable', 'portcullis_code' => $code])))->toMatchSnapshot();
});

it('draws the link on the profile', function (): void {
    ob_start();
    do_action('show_user_profile');

    expect((string) ob_get_clean())->toMatchSnapshot();
});

it('draws the first screen of the sign-on setup', function (): void {
    $this->factors->forget(7);
    $this->user->roles = ['editor'];
    $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = 'editor';
    signOn($this->user);

    expect(pinned(codeScreen()))->toMatchSnapshot();
});

it('counts the days left of the grace period, rounded up', function (int $elapsed, int $left): void {
    $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = 'editor';
    $this->factors->forget(7);
    $requirement = new SecondFactorRequirement(new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings]), $this->factors, $this->clock);

    expect($requirement->daysLeft(7))->toBe(14);

    $this->factors->startGrace(7, $this->clock->now() - $elapsed);

    expect($requirement->daysLeft(7))->toBe($left);
})->with([[0, 14], [1, 14], [86400, 13], [86401, 13], [13 * 86400 + 1, 1]]);

it('hooks late enough to have the last word, and early enough for others to see no session', function (): void {
    expect(array_keys(Wp::$hooks['authenticate']))->toContain(PHP_INT_MAX)
        ->and(array_keys(Wp::$hooks['send_auth_cookies']))->toContain(PHP_INT_MAX)
        ->and(array_keys(Wp::$hooks['wp_login']))->toContain(2);
});

/**
 * @return list<string> Errors and messages of the last screen drawn.
 */
function lastErrors(): array
{
    return Login::$screens[count(Login::$screens) - 1][2] ?? [];
}

/**
 * Turns the account of the test into one receiving its codes by email.
 */
function usesEmail(WP_User $user, InMemorySecondFactorStore $factors): void
{
    $user->user_email = 'ada@example.test';
    $factors->forget($user->ID);
    $factors->enableEmail($user->ID);
}

it('emails a code when the screen is shown, and says where without the whole address', function (): void {
    usesEmail($this->user, $this->factors);
    signOn($this->user);

    $html = codeScreen();
    codeScreen();

    expect($this->mailbox->received)->toHaveCount(1)
        ->and(Login::$cookies)->toBe([])
        ->and($html)->toContain('Enter the code sent by email')
        ->toContain('a•••@example.test')
        ->toContain('value="resend"')
        ->and(str_contains($html, 'ada@example.test'))->toBeFalse()
        ->and(str_contains($html, $this->mailbox->lastCode()))->toBeFalse();
});

it('grants the session on the emailed code', function (): void {
    usesEmail($this->user, $this->factors);
    signOn($this->user);
    codeScreen();

    codeScreen($this->mailbox->lastCode(), $this->step->cookie);

    expect(Login::$cookies)->toBe([[7, false]]);
});

it('counts wrong emailed codes and stops sending once on hold', function (): void {
    usesEmail($this->user, $this->factors);
    signOn($this->user);
    codeScreen();
    $wrong = $this->mailbox->lastCode() === '000000' ? '111111' : '000000';

    codeScreen($wrong, $this->step->cookie);

    expect(lastErrors())->toBe(['portcullis_rejected']);

    for ($attempt = 0; $attempt < 5; $attempt++) {
        codeScreen($wrong, $this->step->cookie);
    }

    expect(lastErrors())->toBe(['portcullis_locked_out']);

    $this->clock->advance(70);
    wizard($this->step, 'resend');

    expect($this->mailbox->received)->toHaveCount(1)
        ->and(Login::$cookies)->toBe([]);
});

it('still emails its code to an account using email once the site no longer offers it', function (): void {
    usesEmail($this->user, $this->factors);
    $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp';
    signOn($this->user);
    codeScreen();

    codeScreen($this->mailbox->lastCode(), $this->step->cookie);

    expect($this->mailbox->received)->toHaveCount(1)
        ->and(Login::$cookies)->toBe([[7, false]]);
});

it('sends another code on request, without checking anything', function (int $seconds, int $emails): void {
    usesEmail($this->user, $this->factors);
    signOn($this->user);
    codeScreen();
    $this->clock->advance($seconds);

    post('portcullis_2fa', ['portcullis_do' => 'resend', 'portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $this->step->cookie)]);

    expect(lastErrors())->toBe(['portcullis_sent'])
        ->and($this->mailbox->received)->toHaveCount($emails);
})->with(['after a minute' => [61, 2], 'too soon' => [10, 1]]);

it('says when enough codes were sent', function (): void {
    usesEmail($this->user, $this->factors);
    $this->factors->saveEmailCode(7, 'hash', array_fill(0, 5, $this->clock->now() - 700));
    signOn($this->user);

    codeScreen();

    expect(lastErrors())->toBe(['portcullis_too_many_codes'])
        ->and($this->mailbox->received)->toBe([]);
});

it('refuses, and points at recovery codes, when the email does not leave', function (): void {
    usesEmail($this->user, $this->factors);
    $this->mailbox->undeliverable = true;
    signOn($this->user);

    expect(codeScreen())->toContain('mode=recovery')
        ->and(lastErrors())->toBe(['portcullis_unsent'])
        ->and(Login::$cookies)->toBe([]);
});

it('sends nothing to someone typing a recovery code, and offers the email back', function (): void {
    usesEmail($this->user, $this->factors);
    signOn($this->user);
    $_GET = ['mode' => 'recovery'];

    expect(codeScreen())->toContain('Enter a recovery code')->toContain('Receive a code by email')
        ->and($this->mailbox->received)->toBe([]);
});

it('does not email a code to an account that uses an app', function (): void {
    signOn($this->user);
    $_GET = [];

    expect(codeScreen())->not->toContain('sent by email')
        ->and($this->mailbox->received)->toBe([]);
});

it('does not accept an emailed code from an account that uses an app', function (): void {
    // A code left over, or planted: only the app of the account counts.
    $this->factors->saveEmailCode(7, (new WordPressRecoveryCodeHasher)->hash('123456'), [$this->clock->now()]);
    signOn($this->user);

    codeScreen('123456', $this->step->cookie);

    expect(Login::$cookies)->toBe([]);
});

/**
 * An account that must set a second factor up, on a site that allows codes by email.
 */
function mayChooseEmail(WP_User $user, InMemorySecondFactorStore $factors): void
{
    mustEnrol($user, $factors);
    $user->user_email = 'ada@example.test';
    $_ENV['PORTCULLIS_2FA_METHODS'] = 'email';
}

it('offers codes by email only where the site allows them', function (): void {
    mustEnrol($this->user, $this->factors);
    $this->user->user_email = 'ada@example.test';
    signOn($this->user);

    expect(str_contains(codeScreen(), 'value="email"'))->toBeFalse();

    // Asking for it anyway sends nothing.
    wizard($this->step, 'email');
    wizard($this->step, 'email_confirm', '000000');

    expect($this->mailbox->received)->toBe([])
        ->and($this->factors->usesEmail(7))->toBeFalse();
});

it('turns codes by email on once one arrived, before opening the session', function (): void {
    mayChooseEmail($this->user, $this->factors);
    signOn($this->user);

    expect(codeScreen())->toContain('value="email"')->toContain('value="start"')->toContain('Weaker protection')
        ->and($this->mailbox->received)->toBe([]);

    expect(wizard($this->step, 'email'))->toContain('a•••@example.test')->toContain('value="email_confirm"')
        ->and($this->mailbox->received)->toHaveCount(1)
        ->and($this->factors->hasSecondFactor(7))->toBeFalse();

    wizard($this->step, 'email_confirm', $this->mailbox->lastCode() === '000000' ? '111111' : '000000');

    expect(lastErrors())->toBe(['portcullis_rejected'])
        ->and($this->factors->hasSecondFactor(7))->toBeFalse();

    $codes = wizard($this->step, 'email_confirm', $this->mailbox->lastCode());

    expect($codes)->toContain('portcullis_codes')->toContain('when an email does not arrive')
        ->and($this->factors->usesEmail(7))->toBeTrue()
        ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10)
        ->and($this->events->heard)->toBe([['enabled by email', 7]])
        ->and(Login::$cookies)->toBe([]);

    wizard($this->step, 'finish');

    expect(Login::$cookies)->toBe([[7, false]]);
});

it('limits the guesses at the code that turns email on', function (): void {
    mayChooseEmail($this->user, $this->factors);
    signOn($this->user);
    wizard($this->step, 'email');

    for ($attempt = 0; $attempt < 6; $attempt++) {
        wizard($this->step, 'email_confirm', 'abc');
    }

    $this->clock->advance(70);
    wizard($this->step, 'email_resend');
    wizard($this->step, 'email_confirm', $this->mailbox->lastCode());

    expect(lastErrors())->toBe(['portcullis_locked_out'])
        ->and($this->mailbox->received)->toHaveCount(1)
        ->and($this->factors->usesEmail(7))->toBeFalse();
});

/**
 * @return string The mark carried by a page drawn after the password.
 */
function markOf(string $html): string
{
    preg_match('/name="portcullis_mark" value="([^"]+)"/', $html, $mark);

    return $mark[1] ?? '';
}

it('asks for the password before sending a first code from account security', function (): void {
    signedIn($this->user);
    mayChooseEmail($this->user, $this->factors);
    $this->user->user_pass = wp_hash_password('s3cret');

    expect(security())->toContain('value="start_email"');

    security(['portcullis_do' => 'start_email', 'portcullis_password' => 'wrong']);
    security(['portcullis_do' => 'email_resend']);

    expect($this->mailbox->received)->toBe([]);

    $mark = markOf(security(['portcullis_do' => 'start_email', 'portcullis_password' => 's3cret']));

    expect($this->mailbox->received)->toHaveCount(1);

    security(['portcullis_do' => 'email_confirm', 'portcullis_code' => $this->mailbox->lastCode()]);

    expect($this->factors->usesEmail(7))->toBeFalse();

    security(['portcullis_do' => 'email_confirm', 'portcullis_mark' => $mark, 'portcullis_code' => '1']);

    expect(lastErrors())->toBe(['portcullis_rejected']);

    $codes = security(['portcullis_do' => 'email_confirm', 'portcullis_mark' => $mark, 'portcullis_code' => $this->mailbox->lastCode()]);

    expect($codes)->toContain('portcullis_codes')
        ->and($this->factors->usesEmail(7))->toBeTrue();
});

it('does not set codes by email up where they are not allowed', function (): void {
    signedIn($this->user);
    $this->factors->forget(7);

    expect(str_contains(security(['portcullis_do' => 'start_email', 'portcullis_password' => 's3cret']), 'value="start_email"'))->toBeFalse()
        ->and($this->mailbox->received)->toBe([]);
});

it('emails a code on request to change something, then accepts it', function (): void {
    signedIn($this->user);
    usesEmail($this->user, $this->factors);
    $this->factors->replaceRecoveryCodes(7, ['a']);

    expect(security())->toContain('Codes sent by email protect your account.')->toContain('value="send"')->toContain('value="app"')
        ->and($this->mailbox->received)->toBe([]);

    security(['portcullis_do' => 'send']);

    expect($this->mailbox->received)->toHaveCount(1)->and(lastErrors())->toBe(['portcullis_sent']);

    $codes = security(['portcullis_do' => 'codes', 'portcullis_code' => $this->mailbox->lastCode()]);

    expect($codes)->toContain('portcullis_codes')->toContain('when an email does not arrive')
        ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10);
});

it('moves from email to an authenticator app after a code', function (): void {
    signedIn($this->user);
    usesEmail($this->user, $this->factors);
    security(['portcullis_do' => 'send']);

    expect(str_contains(security(['portcullis_do' => 'app', 'portcullis_code' => 'abc']), 'portcullis_qr'))->toBeFalse();

    $scan = security(['portcullis_do' => 'app', 'portcullis_code' => $this->mailbox->lastCode()]);

    expect($scan)->toContain('portcullis_qr')
        ->and($this->factors->usesEmail(7))->toBeTrue();

    $code = Totp::codeAt($this->enrol->key(7, 'token-of-this-session'), intdiv($this->clock->now(), 30));
    security(['portcullis_do' => 'confirm', 'portcullis_mark' => markOf($scan), 'portcullis_code' => $code]);

    expect($this->factors->totpSecret(7))->not->toBeNull()
        ->and($this->factors->usesEmail(7))->toBeFalse();
});

it('turns codes by email off after a code', function (): void {
    signedIn($this->user);
    usesEmail($this->user, $this->factors);
    security(['portcullis_do' => 'send']);

    security(['portcullis_do' => 'disable', 'portcullis_code' => $this->mailbox->lastCode()]);

    expect($this->factors->hasSecondFactor(7))->toBeFalse();
});

it('draws the screens that set codes by email up at sign-in', function (): void {
    mayChooseEmail($this->user, $this->factors);
    $_ENV['PORTCULLIS_2FA_GRACE_DAYS'] = '0';
    signOn($this->user);

    expect(pinned(codeScreen()))->toMatchSnapshot()
        ->and(pinned(wizard($this->step, 'email')))->toMatchSnapshot()
        ->and(pinned(wizard($this->step, 'email_confirm', '1')))->toMatchSnapshot()
        ->and(pinned(wizard($this->step, 'email_resend')))->toMatchSnapshot()
        ->and(pinned(wizard($this->step, 'email_confirm', ' '.$this->mailbox->lastCode().' ')))->toMatchSnapshot();
});

it('draws the screens that ask for an emailed code', function (): void {
    usesEmail($this->user, $this->factors);
    signOn($this->user);

    expect(pinned(codeScreen()))->toMatchSnapshot()
        ->and(pinned(codeScreen('1', $this->step->cookie)))->toMatchSnapshot();

    $_GET = ['mode' => 'recovery'];

    expect(pinned(codeScreen()))->toMatchSnapshot();
});

it('draws the account security screens of codes by email', function (): void {
    signedIn($this->user);
    mayChooseEmail($this->user, $this->factors);
    $this->user->user_pass = wp_hash_password('s3cret');
    $this->user->roles = [];

    expect(pinned(security()))->toMatchSnapshot();

    $page = security(['portcullis_do' => 'start_email', 'portcullis_password' => 's3cret']);
    $mark = markOf($page);

    expect(pinned($page))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'email_confirm', 'portcullis_mark' => $mark, 'portcullis_code' => '1'])))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'email_confirm', 'portcullis_mark' => $mark, 'portcullis_code' => ' '.$this->mailbox->lastCode().' '])))->toMatchSnapshot()
        ->and(pinned(security()))->toMatchSnapshot();

    $this->factors->replaceRecoveryCodes(7, ['a', 'b', 'c']);

    expect(pinned(security()))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'send'])))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'codes', 'portcullis_code' => ' '.$this->mailbox->lastCode().' '])))->toMatchSnapshot();
});

it('does not show an app account the actions of email', function (): void {
    signedIn($this->user);
    $this->factors->replaceRecoveryCodes(7, ['a']);

    $html = security(['portcullis_do' => 'send']);

    expect(str_contains($html, 'value="send"') || str_contains($html, 'value="app"'))->toBeFalse()
        ->and($this->mailbox->received)->toBe([]);
});

/**
 * Signs on, types the right code and asks to be trusted.
 *
 * @param  array<string, string>  $get
 */
function signOnAndTrust(WP_User $user, FakeLoginStep $step, string $code, array $get = []): void
{
    signOn($user);
    $_GET = $get;
    post('portcullis_2fa', ['portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $step->cookie), 'portcullis_code' => $code, 'portcullis_trust' => '1']);
    $_GET = [];
    Login::$cookies = [];
    Login::$currentUser = 0;
}

it('offers to trust the browser only where the site allows it', function (): void {
    signOn($this->user);

    expect(str_contains(codeScreen(), 'portcullis_trust'))->toBeFalse();

    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';

    expect(codeScreen())->toContain('portcullis_trust')->toContain('for 30 days');

    $_GET = ['mode' => 'recovery'];

    expect(str_contains(codeScreen(), 'portcullis_trust'))->toBeFalse();
});

it('does not ask a trusted browser for its code again, until the days are over', function (int $later, bool $spared): void {
    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
    signOnAndTrust($this->user, $this->step, Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)));

    expect($this->step->trusted[7][1])->toBe($this->clock->now() + 30 * 86400);

    $this->clock->advance($later);
    ($this->nextRequest)();
    signOn($this->user);

    expect(Login::$cookies)->toBe($spared ? [[7, false]] : []);
})->with(['the next day' => [86400, true], 'after thirty days' => [30 * 86400, false]]);

it('asks a trusted browser for the passkey once it can sign in alone', function (): void {
    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
    $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp,passkey';
    signOnAndTrust($this->user, $this->step, Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)));
    passkeysAlone($this->factors);
    $_ENV['PORTCULLIS_PASSWORDLESS'] = 'true';
    ($this->nextRequest)();
    signOn($this->user);

    expect(Login::$cookies)->toBe([])
        ->and(str_contains(codeScreen(), 'portcullis_trust'))->toBeFalse();
});

it('asks again once trust is withdrawn', function (Closure $withdraw): void {
    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
    signOnAndTrust($this->user, $this->step, Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)));
    $this->clock->advance(86400);

    $withdraw->call($this);
    ($this->nextRequest)();
    signOn($this->user);

    expect(Login::$cookies)->toBe([]);
})->with([
    'by the site' => [function (): void {
        unset($_ENV['PORTCULLIS_2FA_TRUSTED_DAYS']);
    }],
    'by a shorter duration' => [function (): void {
        $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '1';
    }],
    'by a new password' => [function (): void {
        $this->user->user_pass = 'another-hash';
    }],
    'by a new second factor' => [function (): void {
        $this->factors->saveTotp(7, (string) $this->factors->totpSecret(7), 1);
    }],
    'from another browser' => [function (): void {
        $this->step->trusted[7] = [str_repeat('0', 64), 0];
    }],
]);

it('keeps trust when WordPress rewrites the password hash while signing on', function (): void {
    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
    signOnAndTrust($this->user, $this->step, Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)));

    $current = 'hash-of-the-password';

    foreach (['second-hash', 'third-hash'] as $rewritten) {
        // The object being signed on keeps the old hash, the stored one is new.
        $signing = new WP_User(7, 'ada');
        $signing->user_pass = $current;
        $stored = new WP_User(7, 'ada');
        $stored->user_pass = $rewritten;
        Wp::$usersById[7] = $stored;

        ($this->nextRequest)();
        signOn($signing);
        $current = $rewritten;
    }

    expect(Login::$cookies)->toBe([[7, false], [7, false]]);
});

it('trusts nothing after a wrong code, a recovery code, or an unticked box', function (): void {
    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
    $code = Totp::codeAt($this->secret, intdiv($this->clock->now(), 30));

    signOnAndTrust($this->user, $this->step, 'abc');
    $this->factors->replaceRecoveryCodes(7, [(new WordPressRecoveryCodeHasher)->hash('ABCDEFGHJKLMNPQR')]);
    ($this->nextRequest)();
    signOnAndTrust($this->user, $this->step, 'ABCD-EFGH-JKLM-NPQR', ['mode' => 'recovery']);
    ($this->nextRequest)();
    signOn($this->user);
    codeScreen($code, $this->step->cookie);

    expect($this->step->trusted)->toBe([])
        ->and(Login::$cookies)->toBe([[7, false]]);
});

it('lets the account ask every browser for a code again', function (): void {
    signedIn($this->user);
    $this->factors->saveTrustedBrowsers(7, ['a' => 1, 'b' => 2], 'password');

    expect(security())->toContain('2 trusted browsers.')->toContain('value="forget_browsers"');

    $html = security(['portcullis_do' => 'forget_browsers']);

    expect($this->factors->trustedBrowsers(7))->toBe([])
        ->and(lastErrors())->toBe(['portcullis_forgotten'])
        ->and(str_contains($html, 'value="forget_browsers"'))->toBeFalse();
});

/**
 * Turns the account of the test into one using a method added to the site.
 */
function usesAddedMethod(WP_User $user, InMemorySecondFactorStore $factors): FakeSecondFactorMethod
{
    $method = new FakeSecondFactorMethod;
    add_filter('pollora/portcullis/second_factor_methods', fn (): array => [$method]);
    $factors->enableMethod($user->ID, 'sms');

    return $method;
}

it('asks what the added method of the account needs, and opens the session on a right answer', function (): void {
    $method = usesAddedMethod($this->user, $this->factors);
    signOn($this->user);
    $token = $this->step->cookie;

    $html = codeScreen();

    expect(Login::$cookies)->toBe([])
        ->and($html)->toContain('>Text message</h2>')
        ->toContain('Type the code sent to your phone.')
        ->toContain('autocomplete="one-time-code" autocapitalize="off"')
        ->toContain('value="resend"')
        ->toContain('Use a recovery code')
        ->and(str_contains($html, 'maxlength'))->toBeFalse()
        ->and($method->heard)->toBe([['prompt', 7, false]]);

    codeScreen('wrong', $token);

    expect(Login::$cookies)->toBe([])->and(Login::$screens[count(Login::$screens) - 1][2])->toContain('portcullis_rejected');

    codeScreen('open sesame', $token);

    expect(Login::$cookies)->toBe([[7, false]]);
});

it('lets the person ask the added method to send again, when it can', function (): void {
    $method = usesAddedMethod($this->user, $this->factors);
    signOn($this->user);
    $_POST = ['portcullis_do' => 'resend', 'portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $this->step->cookie)];
    ob_start();

    try {
        do_action('login_form_portcullis_2fa');
    } catch (ResponseSent) {
    }

    ob_end_clean();

    expect($method->heard)->toBe([['prompt', 7, true]]);

    $method->resends = false;

    expect(str_contains(codeScreen(), 'value="resend"'))->toBeFalse();
});

it('takes a recovery code from an account using an added method, without asking it to send anything', function (): void {
    $method = usesAddedMethod($this->user, $this->factors);
    $this->factors->replaceRecoveryCodes(7, [(new WordPressRecoveryCodeHasher)->hash('ABCDEFGHJKLMNP23')]);
    signOn($this->user);
    $token = $this->step->cookie;
    $_GET['mode'] = 'recovery';

    expect(codeScreen())->toContain('Enter a recovery code')->toContain('Use Text message')
        ->and($method->heard)->toBe([]);

    codeScreen('ABCD-EFGH-JKLM-NP23', $token);

    expect(Login::$cookies)->toBe([[7, false]])->and($method->heard)->toBe([]);
});

it('still holds an account whose method is no longer registered, for a recovery code only', function (): void {
    $this->factors->enableMethod(7, 'gone');
    $this->factors->replaceRecoveryCodes(7, [(new WordPressRecoveryCodeHasher)->hash('ABCDEFGHJKLMNP23')]);
    signOn($this->user);
    $token = $this->step->cookie;

    $html = codeScreen('open sesame', $token);

    expect(Login::$cookies)->toBe([])
        ->and($html)->toContain('Enter a recovery code')
        ->and(str_contains($html, 'mode=recovery">'))->toBeFalse()
        ->and(str_contains($html, 'Use my authenticator app'))->toBeFalse()
        ->and(Login::$screens[count(Login::$screens) - 1][2])->toContain('portcullis_unreadable');

    codeScreen('ABCD-EFGH-JKLM-NP23', $token);

    expect(Login::$cookies)->toBe([[7, false]]);
});

it('lets nobody in when the added method fails', function (): void {
    $method = usesAddedMethod($this->user, $this->factors);
    $method->broken = true;
    signOn($this->user);

    $previous = (string) ini_set('error_log', '/dev/null');
    codeScreen('open sesame', $this->step->cookie);
    ini_set('error_log', $previous);

    expect(Login::$cookies)->toBe([]);
});

/**
 * An account that must set a second factor up, on a site with an added method.
 */
function offersAddedMethod(WP_User $user, InMemorySecondFactorStore $factors): FakeSecondFactorMethod
{
    $_ENV['PORTCULLIS_2FA_METHODS'] = 'sms';
    mustEnrol($user, $factors);
    $method = new FakeSecondFactorMethod;
    add_filter('pollora/portcullis/second_factor_methods', fn (): array => [$method]);

    return $method;
}

/**
 * A button of the sign-on setup, with what is typed in the field.
 */
function pressDuringSignOn(?string $token, string $button, string $code = ''): string
{
    $_POST = ['portcullis_do' => $button, 'portcullis_code' => $code, 'portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $token)];
    unset(Wp::$hooks['send_auth_cookies'], Wp::$hooks['set_auth_cookie'], Wp::$hooks['wp_login'][2]);
    ob_start();

    try {
        do_action('login_form_portcullis_2fa');
    } catch (ResponseSent) {
    }

    return (string) ob_get_clean();
}

it('offers an added method only to the accounts it is available for', function (): void {
    $method = offersAddedMethod($this->user, $this->factors);
    signOn($this->user);

    expect(codeScreen())->toContain('value="method:sms"')->toContain('Use Text message instead');

    $method->available = false;

    expect(str_contains(codeScreen(), 'value="method:sms"'))->toBeFalse()
        ->and(pressDuringSignOn($this->step->cookie, 'method_confirm:sms', 'open sesame'))->toContain('Protect your account')
        ->and($this->factors->method(7))->toBeNull();
});

it('turns an added method on once it works, before opening the session', function (): void {
    $method = offersAddedMethod($this->user, $this->factors);
    signOn($this->user);
    $token = $this->step->cookie;

    expect(pressDuringSignOn($token, 'method:sms'))
        ->toContain('Type the code sent to your phone.')
        ->toContain('value="method_confirm:sms"')
        ->toContain('value="method_resend:sms"')
        ->and($method->heard)->toBe([['prompt', 7, false]]);

    pressDuringSignOn($token, 'method_resend:sms');

    expect($method->heard[1])->toBe(['prompt', 7, true]);

    pressDuringSignOn($token, 'method_confirm:sms', 'wrong');

    expect($this->factors->method(7))->toBeNull()->and(Login::$cookies)->toBe([]);

    $codes = pressDuringSignOn($token, 'method_confirm:sms', 'open sesame');

    expect($codes)->toContain('Keep these recovery codes')->toContain('when Text message is not at hand')
        ->and($this->factors->method(7))->toBe('sms')
        ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10)
        ->and($this->events->heard)->toBe([['enabled with Text message', 7]])
        ->and(Login::$cookies)->toBe([]);

    pressDuringSignOn($token, 'finish');

    expect(Login::$cookies)->toBe([[7, false]]);
});

it('locks the setup of an added method after too many wrong answers', function (): void {
    $method = offersAddedMethod($this->user, $this->factors);
    signOn($this->user);
    $token = $this->step->cookie;

    foreach (range(1, 6) as $ignored) {
        pressDuringSignOn($token, 'method_confirm:sms', 'wrong');
    }

    $method->heard = [];
    pressDuringSignOn($token, 'method_confirm:sms', 'open sesame');

    expect($method->heard)->toBe([])
        ->and($this->factors->method(7))->toBeNull()
        ->and(Login::$screens[count(Login::$screens) - 1][2])->toContain('portcullis_locked_out');
});

it('sets an added method up from the account screen, behind the password', function (): void {
    $method = offersAddedMethod($this->user, $this->factors);
    signedIn($this->user);

    expect(security())->toContain('value="start_method:sms"');

    security(['portcullis_do' => 'start_method:sms', 'portcullis_password' => 'wrong']);
    security(['portcullis_do' => 'method_confirm:sms', 'portcullis_code' => 'open sesame']);

    expect($this->factors->method(7))->toBeNull()->and($method->heard)->toBe([]);

    $page = security(['portcullis_do' => 'start_method:sms', 'portcullis_password' => 's3cret']);
    $mark = markOf($page);

    expect($page)->toContain('Type the code sent to your phone.');

    security(['portcullis_do' => 'method_confirm:sms', 'portcullis_mark' => $mark, 'portcullis_code' => 'wrong']);

    expect(lastErrors())->toBe(['portcullis_rejected']);

    expect(security(['portcullis_do' => 'method_confirm:gone', 'portcullis_mark' => $mark]))->toContain('portcullis_password');

    $codes = security(['portcullis_do' => 'method_confirm:sms', 'portcullis_mark' => $mark, 'portcullis_code' => 'open sesame']);

    expect($codes)->toContain('portcullis_codes')->and($this->factors->method(7))->toBe('sms');
});

it('manages an account using an added method', function (): void {
    signedIn($this->user);
    $method = usesAddedMethod($this->user, $this->factors);

    expect(security())->toContain('Text message protects your account.')->toContain('value="send"')->toContain('value="app"')
        ->and($method->heard)->toBe([]);

    security(['portcullis_do' => 'send']);

    expect($method->heard)->toBe([['prompt', 7, true]])->and(lastErrors())->toBe(['portcullis_sent']);

    expect(security(['portcullis_do' => 'codes', 'portcullis_code' => 'open sesame']))->toContain('when Text message is not at hand');

    security(['portcullis_do' => 'disable', 'portcullis_code' => 'open sesame']);

    expect($this->factors->hasSecondFactor(7))->toBeFalse()
        ->and($method->heard[count($method->heard) - 1])->toBe(['forget', 7, '']);
});

it('tells a method to forget an account that moves to an authenticator app', function (): void {
    signedIn($this->user);
    $method = usesAddedMethod($this->user, $this->factors);

    $mark = markOf(security(['portcullis_do' => 'app', 'portcullis_code' => 'open sesame']));
    $secret = $this->enrol->key(7, 'token-of-this-session');
    security(['portcullis_do' => 'confirm', 'portcullis_mark' => $mark, 'portcullis_code' => Totp::codeAt($secret, intdiv($this->clock->now(), 30))]);

    expect($this->factors->method(7))->toBeNull()
        ->and($this->factors->totpSecret(7))->not->toBeNull()
        ->and($method->heard[count($method->heard) - 1])->toBe(['forget', 7, '']);
});

it('says so when the method of the account is no longer there', function (): void {
    signedIn($this->user);
    $this->factors->enableMethod(7, 'gone');

    $html = security();

    expect($html)->toContain('Your second factor is not available on this site at the moment.')
        ->toContain('value="app"')
        ->and(str_contains($html, 'value="send"'))->toBeFalse();
});

it('pins the screens of an added method during the sign-on', function (): void {
    $method = offersAddedMethod($this->user, $this->factors);
    signOn($this->user);

    expect(pinned(codeScreen()))->toMatchSnapshot()
        ->and(pinned(wizard($this->step, 'method:sms')))->toMatchSnapshot()
        ->and(pinned(wizard($this->step, 'method_confirm:sms', 'wrong')))->toMatchSnapshot();

    $method->resends = false;

    expect(pinned(wizard($this->step, 'method:sms')))->toMatchSnapshot()
        ->and(pinned(wizard($this->step, 'method_confirm:sms', ' open sesame ')))->toMatchSnapshot();
});

it('pins the code screen of an account using an added method', function (): void {
    $method = usesAddedMethod($this->user, $this->factors);
    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
    signOn($this->user);

    expect(pinned(codeScreen()))->toMatchSnapshot()
        ->and(pinned(codeScreen('wrong', $this->step->cookie)))->toMatchSnapshot();

    $method->resends = false;

    expect(pinned(codeScreen()))->toMatchSnapshot();

    $_GET['mode'] = 'recovery';

    expect(pinned(codeScreen()))->toMatchSnapshot();

    unset($_GET['mode']);
    $this->factors->enableMethod(7, 'gone');

    expect(pinned(codeScreen()))->toMatchSnapshot();
});

it('pins the account screen around an added method', function (): void {
    $method = offersAddedMethod($this->user, $this->factors);
    signedIn($this->user);

    expect(pinned(security()))->toMatchSnapshot();

    $page = security(['portcullis_do' => 'start_method:sms', 'portcullis_password' => 's3cret']);
    $mark = markOf($page);

    expect(pinned($page))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'method_resend:sms', 'portcullis_mark' => $mark])))->toMatchSnapshot()
        ->and($method->heard[count($method->heard) - 1])->toBe(['prompt', 7, true])
        ->and(pinned(security(['portcullis_do' => 'method_confirm:sms', 'portcullis_mark' => $mark, 'portcullis_code' => 'wrong'])))->toMatchSnapshot()
        ->and(pinned(security(['portcullis_do' => 'method_confirm:sms', 'portcullis_mark' => $mark, 'portcullis_code' => ' open sesame '])))->toMatchSnapshot()
        ->and(pinned(security()))->toMatchSnapshot();

    $this->factors->replaceRecoveryCodes(7, ['a', 'b', 'c']);

    expect(pinned(security(['portcullis_do' => 'send'])))->toMatchSnapshot();

    $method->resends = false;

    expect(pinned(security()))->toMatchSnapshot();

    $this->factors->enableMethod(7, 'gone');

    expect(pinned(security()))->toMatchSnapshot();
});

it('does not offer a registered method the settings do not allow', function (): void {
    $method = offersAddedMethod($this->user, $this->factors);
    unset($_ENV['PORTCULLIS_2FA_METHODS']);
    signOn($this->user);
    $token = $this->step->cookie;

    expect(str_contains(codeScreen(), 'value="method:sms"'))->toBeFalse();

    pressDuringSignOn($token, 'method:sms');
    pressDuringSignOn($token, 'method_confirm:sms', 'open sesame');
    signedIn($this->user);

    expect(str_contains(security(), 'start_method:sms'))->toBeFalse();

    security(['portcullis_do' => 'start_method:sms', 'portcullis_password' => 's3cret']);

    expect($method->heard)->toBe([])->and($this->factors->method(7))->toBeNull();
});

it('holds the session a password reset would open', function (string $protected): void {
    if ($protected === 'no') {
        $this->factors->forget(7);
    }

    do_action('password_reset', $this->user, 'new password');
    wp_set_auth_cookie(7);

    expect(Login::$cookies)->toBe($protected === 'yes' ? [] : [[7, false]]);
})->with(['yes', 'no']);

it('does not let one application password vouch for the next sign-on of the request', function (): void {
    $other = new WP_User(8, 'mallory');
    Login::$ajax = true;

    do_action('application_password_did_authenticate', $other, []);

    expect(apply_filters('authenticate', $this->user, 'ada', 'correct horse'))->toBeInstanceOf(WP_Error::class);
});

it('does not take the application password of another account for this one', function (): void {
    Login::$ajax = true;
    add_filter('authenticate', function (mixed $user): mixed {
        do_action('application_password_did_authenticate', new WP_User(8, 'mallory'), []);

        return $user;
    }, 20);

    expect(apply_filters('authenticate', $this->user, 'ada', 'correct horse'))->toBeInstanceOf(WP_Error::class);
});

it('never proves in one sign-on a key shown in another', function (): void {
    $noted = $this->enrol->key(7, 'sign-on of somebody else');
    $mine = $this->enrol->key(7, 'my sign-on');

    expect($mine->toBase32())->not->toBe($noted->toBase32())
        ->and($this->enrol->key(7, 'my sign-on')->toBase32())->toBe($mine->toBase32())
        ->and($this->enrol->confirm(7, Totp::codeAt($noted, intdiv($this->clock->now(), 30)), 'my sign-on'))->toBeNull()
        ->and($this->enrol->confirm(7, Totp::codeAt($mine, intdiv($this->clock->now(), 30)), 'sign-on of somebody else'))->toBeNull();
});

/**
 * @return ArrayObject<int, list<mixed>> What the sign-on told its listeners.
 */
function signInReports(): ArrayObject
{
    /** @var ArrayObject<int, list<mixed>> $heard */
    $heard = new ArrayObject;

    foreach (['passed', 'failed'] as $event) {
        add_action('pollora/portcullis/second_factor_'.$event, function (mixed ...$arguments) use ($heard, $event): void {
            $heard[] = [$event, ...array_values($arguments)];
        }, 10, 2);
    }

    return $heard;
}

it('reports a refused code, then how the account got in', function (): void {
    $heard = signInReports();
    signOn($this->user);
    $token = (string) $this->step->cookie;
    $right = Totp::codeAt($this->secret, intdiv($this->clock->now(), 30));

    codeScreen($right === '000000' ? '111111' : '000000', $token);
    codeScreen($right, $token);

    expect($heard->getArrayCopy())->toBe([['failed', 7], ['passed', 7, 'totp']]);
});

it('reports a recovery code, a code by email and an added method as such', function (string $kind): void {
    $recovery = (new GenerateRecoveryCodes($this->factors, new WordPressRecoveryCodeHasher))->generate(7);

    if ($kind === 'email') {
        usesEmail($this->user, $this->factors);
    } elseif ($kind === 'sms') {
        usesAddedMethod($this->user, $this->factors);
    }

    $heard = signInReports();
    signOn($this->user);
    codeScreen();

    codeScreen(match ($kind) {
        'email' => $this->mailbox->lastCode(),
        'sms' => 'open sesame',
        default => $recovery[0],
    }, $this->step->cookie);

    expect($heard->getArrayCopy())->toBe([['passed', 7, $kind]]);
})->with(['recovery' => ['recovery_code'], 'email' => ['email'], 'added' => ['sms']]);

it('lets nobody out because a listener failed', function (): void {
    $log = (string) tempnam(sys_get_temp_dir(), 'portcullis-log');
    $previous = ini_set('error_log', $log);
    add_action('pollora/portcullis/second_factor_passed', fn () => throw new RuntimeException('journal down'));
    signOn($this->user);

    codeScreen(Totp::codeAt($this->secret, intdiv($this->clock->now(), 30)), $this->step->cookie);

    expect(Login::$currentUser)->toBe(7)
        ->and((string) file_get_contents($log))->toContain('A listener of pollora/portcullis/second_factor_passed failed: journal down');

    ini_set('error_log', (string) $previous);
    unlink($log);
});

it('hooks each step where it can neither be preceded nor miss an argument', function (): void {
    $registered = [];

    foreach (Wp::$hooks as $hook => $priorities) {
        foreach ($priorities as $priority => $callbacks) {
            foreach ($callbacks as [$callback, $arguments]) {
                if (is_array($callback) && $callback[0] === $this->gate) {
                    $registered[] = [$hook, $callback[1], $priority, $arguments];
                }
            }
        }
    }

    expect($registered)->toEqualCanonicalizing([
        ['authenticate', 'forgetApplicationPassword', PHP_INT_MIN, 1],
        ['application_password_did_authenticate', 'noteApplicationPassword', 10, 1],
        ['password_reset', 'holdAfterReset', 10, 1],
        ['authenticate', 'hold', PHP_INT_MAX, 3],
        ['set_auth_cookie', 'destroyHeldSession', 10, 6],
        ['send_auth_cookies', 'holdCookies', PHP_INT_MAX, 4],
        ['wp_login', 'askForCode', 2, 2],
    ]);
});

/**
 * Codes of the errors and messages the last screen showed.
 *
 * @return list<string|int>
 */
function shownErrors(): array
{
    $last = end(Login::$screens);

    return is_array($last) ? array_values($last[2]) : [];
}

/**
 * The code the authenticator app of Ada shows now, a period later each time.
 */
function nextCode(FrozenClock $clock, TotpSecret $secret): string
{
    $clock->advance(30);

    return Totp::codeAt($secret, intdiv($clock->now(), 30));
}

describe('passkeys on the security screen', function (): void {
    beforeEach(function (): void {
        signedIn($this->user);
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
    });

    it('lists the passkeys of the account, names escaped, with a way to add one', function (): void {
        $this->factors->addPasskey(7, new Passkey("\x00one", 'cose', 0, 'example.test', '<b>Ada</b>', 86400, 172800));
        $this->factors->addPasskey(7, new Passkey('two', 'cose', 0, 'example.test', 'Phone', 0));

        $screen = security();

        expect($screen)->not->toContain('<b>Ada</b>')
            ->and($screen)->toContain('&lt;b&gt;Ada&lt;/b&gt;')
            ->toContain('added 1970-01-02, last used 1970-01-03')
            ->toContain('added 1970-01-01, never used')
            ->toContain('value="passkey_remove:'.Passkey::encode("\x00one").'"')
            ->toContain('value="passkey_add"');
    });

    it('suggests signing in with a passkey alone to who may change the setting, once they hold a passkey', function (): void {
        $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Phone', 0));
        Wp::$capabilities = ['manage_options'];

        expect(security())->toContain('<p style="color:#646970;margin:12px 0 0">With a passkey you could sign in without a password or a code. <a href="'.esc_url(PasswordlessHealth::settingsUrl()).'">Turn it on in the settings</a></p>');
    });

    it('does not suggest it to who may not change the setting, to who holds no passkey, or once it is on or fixed', function (Closure $spoil): void {
        $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Phone', 0));
        Wp::$capabilities = ['manage_options'];
        $spoil($this);

        expect(security())->not->toContain('Turn it on in the settings');
    })->with([
        'may not change the setting' => [fn ($test) => Wp::$capabilities = ['read']],
        'no passkey' => [fn ($test) => $test->factors->removePasskey(7, 'one')],
        'already on' => [fn ($test) => $test->offerLayer->values = ['enabled' => true, 'passwordless' => true]],
        'second step off' => [fn ($test) => $test->offerLayer->values = ['enabled' => false]],
    ]);

    it('offers no passkey where they cannot work', function (Closure $spoil): void {
        $spoil($this);

        expect(security())->not->toContain('passkey_add');
    })->with([
        'site browsers refuse them' => [fn ($test) => $test->relyingParty->party = null],
        'library missing' => [fn ($test) => $test->passkeyVerifier->available = false],
        'not among the allowed methods' => [fn () => $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp'],
        'account without a second factor' => [fn ($test) => $test->factors->forget(7)],
    ]);

    it('asks for a code before letting a passkey be created', function (): void {
        $refused = security(['portcullis_do' => 'passkey_add', 'portcullis_code' => '000000']);

        expect($refused)->not->toContain('portcullis_passkey_options')
            ->and(shownErrors())->toBe(['portcullis_rejected'])
            ->and($this->factors->passkeyChallenge(7))->toBeNull();

        $page = security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);
        preg_match('#<script type="application/json" id="portcullis_passkey_options">(.*?)</script>#', $page, $found);
        $options = json_decode($found[1] ?? '', true);

        expect($options['rp']['id'] ?? null)->toBe('example.test')
            ->and($options['user']['name'] ?? null)->toBe('ada')
            ->and($options['authenticatorSelection']['userVerification'] ?? null)->toBe('required')
            ->and($page)->toContain('data-ceremony="create"')->toContain('navigator.credentials')
            ->and($this->factors->passkeyChallenge(7))->not->toBeNull();
    });

    it('keeps the passkey the browser created, once, and signs other sessions out', function (): void {
        security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);
        $answer = '{"id":"abc","response":{"clientDataJSON":"x"}}';

        $done = security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => wp_slash($answer), 'portcullis_passkey_name' => wp_slash('Ada\'s "laptop"')]);

        expect(shownErrors())->toBe(['portcullis_passkey_added'])
            ->and($done)->toContain('Ada&#039;s &quot;laptop&quot;')
            ->and($this->passkeyVerifier->answers)->toBe([$answer])
            ->and($this->passkeyVerifier->ceremonies[0]->origins)->toBe(['https://example.test'])
            ->and($this->factors->passkeys(7)[0]->name)->toBe('Ada\'s "laptop"')
            ->and(Login::$sessions)->toBe(['current'])
            ->and($this->events->heard)->toContain(['enabled with passkey', 7]);

        security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => $answer]);
        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and($this->passkeyVerifier->answers)->toHaveCount(1);
    });

    it('refuses what the verifier refuses, and an answer the session was given no challenge for', function (): void {
        security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);
        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and($this->passkeyVerifier->answers)->toBe([]);

        security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);
        $this->passkeyVerifier->created = null;

        security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);
        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and($this->factors->passkeys(7))->toBe([]);
    });

    it('says when the account already has that passkey', function (): void {
        $this->factors->addPasskey(7, new Passkey('credential', 'cose', 0, 'example.test', 'Phone', 0));
        security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);
        expect(shownErrors())->toBe(['portcullis_passkey_known']);
    });

    it('takes no passkey from a post without its nonce', function (): void {
        security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        post('portcullis_security', ['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);

        expect($this->passkeyVerifier->answers)->toBe([]);
    });

    it('draws the passkeys of the account, and the page that creates one', function (): void {
        Wp::$options['date_format'] = 'd/m/Y';
        $this->user->display_name = 'Ada Lovelace';
        $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Laptop', 86400, 172800));

        expect(pinned((string) preg_replace('/"challenge":"[A-Za-z0-9_-]+"/', '"challenge":"CHALLENGE"', security())))->toMatchSnapshot();

        $page = security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);
        preg_match('#id="portcullis_passkey_options">(.*?)</script>#', $page, $found);
        $options = json_decode($found[1] ?? '', true);
        $page = (string) preg_replace(['/"challenge":"[A-Za-z0-9_-]+"/', '/"user":\{"id":"[A-Za-z0-9_-]+"/'], ['"challenge":"CHALLENGE"', '"user":{"id":"HANDLE"'], $page);

        expect($options['user']['displayName'])->toBe('Ada Lovelace')
            ->and($options['rp']['name'])->toBe('Bee & Co')
            ->and(pinned($page))->toMatchSnapshot();
    });

    it('names the person by login when it has no display name', function (): void {
        $this->user->display_name = '';

        $page = security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        expect($page)->toContain('"displayName":"ada"');
    });

    it('checks an empty answer, and names the key by default, when the fields are missing', function (): void {
        security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        security(['portcullis_do' => 'passkey_confirm']);

        expect($this->passkeyVerifier->answers)->toBe([''])
            ->and($this->factors->passkeys(7)[0]->name)->toBe('Passkey');
    });

    it('asks for a code before removing a passkey', function (): void {
        $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Phone', 0));
        $remove = 'passkey_remove:'.Passkey::encode('one');

        security(['portcullis_do' => $remove, 'portcullis_code' => '000000']);
        expect($this->factors->passkeys(7))->toHaveCount(1);

        security(['portcullis_do' => $remove, 'portcullis_code' => nextCode($this->clock, $this->secret)]);
        expect(shownErrors())->toBe(['portcullis_passkey_removed'])
            ->and($this->factors->passkeys(7))->toBe([])
            ->and($this->factors->totpSecret(7))->not->toBeNull();

        security(['portcullis_do' => $remove, 'portcullis_code' => nextCode($this->clock, $this->secret)]);
        expect(shownErrors())->toBe(['portcullis_passkey_missing']);
    });
});

/**
 * What the browser answers with the passkey `credential` of Ada, slashes and quotes included.
 */
function confirmingAnswer(): string
{
    return (string) json_encode(['rawId' => Passkey::encode('credential'), 'note' => "it's \\ fine"]);
}

describe('passkeys confirming a change', function (): void {
    beforeEach(function (): void {
        signedIn($this->user);
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
        $this->factors->addPasskey(7, $this->key = new Passkey('credential', 'cose', 2, 'example.test', 'Phone', 0));
        $this->passkeyVerifier->counter = 3;
    });

    it('asks for a passkey when the code is left empty, with a challenge of this session', function (): void {
        $page = security();
        preg_match('#<script type="application/json" id="portcullis_passkey_options">(.*?)</script>#', $page, $found);
        $options = json_decode($found[1] ?? '', true);

        expect($page)->toContain('<form id="loginform" data-ceremony="confirm"')
            ->toContain('Leave it empty to confirm with a passkey.')
            ->toContain('id="portcullis_code" class="input" autocomplete="one-time-code"')
            ->toContain('name="portcullis_passkey" value=""')
            ->and($options['rpId'] ?? null)->toBe('example.test')
            ->and($options['allowCredentials'][0]['id'] ?? null)->toBe(Passkey::encode('credential'))
            ->and($this->factors->passkeyChallenge(7))->toStartWith('confirm:'.hash('sha256', 'token-of-this-session').':');
    });

    it('asks for the code alone where no passkey can confirm', function (Closure $spoil): void {
        $spoil->call($this);

        $page = security();

        expect($page)->toContain('id="portcullis_code" class="input" required')
            ->and($page)->not->toContain('data-ceremony')
            ->and($page)->not->toContain('Leave it empty')
            ->and($this->factors->passkeyChallenge(7))->toBeNull();
    })->with([
        'site browsers refuse them' => [function (): void {
            $this->relyingParty->party = null;
        }],
        'library missing' => [function (): void {
            $this->passkeyVerifier->available = false;
        }],
        'not among the allowed methods' => [function (): void {
            $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp';
        }],
        'no key for this address' => [function (): void {
            $this->relyingParty->party = PasskeyRelyingParty::at('https://other.test/wp-login.php');
        }],
    ]);

    it('renews the recovery codes on a passkey of the account, and keeps its counter', function (): void {
        security();

        $page = security(['portcullis_do' => 'codes', 'portcullis_passkey' => wp_slash(confirmingAnswer())]);

        expect($page)->toContain('portcullis_codes')
            ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10)
            ->and($this->passkeyVerifier->answers)->toBe([confirmingAnswer()])
            ->and($this->passkeyVerifier->ceremonies[0]->origins)->toBe(['https://example.test'])
            ->and($this->factors->passkeys(7))->toEqual([$this->key->usedAt(3, $this->clock->now())]);
    });

    it('removes a passkey on a passkey', function (): void {
        $this->factors->addPasskey(7, new Passkey('other', 'cose', 0, 'example.test', 'Laptop', 0));
        security();

        security(['portcullis_do' => 'passkey_remove:'.Passkey::encode('other'), 'portcullis_passkey' => wp_slash(confirmingAnswer())]);

        expect(shownErrors())->toBe(['portcullis_passkey_removed'])
            ->and(array_map(static fn (Passkey $key): string => $key->id, $this->factors->passkeys(7)))->toBe(['credential']);
    });

    it('takes each answer once', function (): void {
        security();
        security(['portcullis_do' => 'codes', 'portcullis_passkey' => wp_slash(confirmingAnswer())]);
        $this->factors->addPasskey(7, new Passkey('other', 'cose', 0, 'example.test', 'Laptop', 0));
        // Whatever the next page issued is gone: the same answer comes back.
        $this->factors->savePasskeyChallenge(7, '');

        security(['portcullis_do' => 'passkey_remove:'.Passkey::encode('other'), 'portcullis_passkey' => wp_slash(confirmingAnswer())]);

        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and($this->factors->passkeys(7))->toHaveCount(2)
            ->and($this->passkeyVerifier->answers)->toHaveCount(1);
    });

    it('takes no answer asked for something else, or by another session', function (Closure $issue): void {
        $issue(new PasskeyChallenges($this->factors, $this->clock));

        security(['portcullis_do' => 'codes', 'portcullis_passkey' => wp_slash(confirmingAnswer())]);

        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and($this->passkeyVerifier->answers)->toBe([])
            ->and($this->factors->recoveryCodeHashes(7))->toBe([]);
    })->with([
        'a sign-on of this session' => [fn (PasskeyChallenges $challenges) => $challenges->issue(7, PasskeyChallenges::SIGN_IN, 'token-of-this-session')],
        'an enrolment of this session' => [fn (PasskeyChallenges $challenges) => $challenges->issue(7, PasskeyChallenges::ENROL, 'token-of-this-session')],
        'a change in another session' => [fn (PasskeyChallenges $challenges) => $challenges->issue(7, PasskeyChallenges::CONFIRM, 'another-session')],
        'nothing' => [fn () => null],
    ]);

    it('counts each refused passkey as a wrong code, and says it was the passkey', function (): void {
        $this->passkeyVerifier->counter = null;
        security();

        foreach (range(1, 5) as $ignored) {
            security(['portcullis_do' => 'codes', 'portcullis_passkey' => wp_slash(confirmingAnswer())]);

            expect(shownErrors())->toBe(['portcullis_rejected'])
                ->and(Login::$shown?->get_error_message())->toBe('That passkey could not be verified. Try again, or type a code.');
        }

        security(['portcullis_do' => 'codes', 'portcullis_passkey' => wp_slash(confirmingAnswer())]);

        expect(shownErrors())->toBe(['portcullis_locked_out'])
            ->and($this->passkeyVerifier->answers)->toHaveCount(5)
            ->and($this->factors->recoveryCodeHashes(7))->toBe([]);
    });

    it('checks the code when no passkey can confirm, whatever the form carried', function (): void {
        $this->relyingParty->party = null;

        $page = security(['portcullis_do' => 'codes', 'portcullis_passkey' => wp_slash(confirmingAnswer()), 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        expect($page)->toContain('portcullis_codes')
            ->and($this->passkeyVerifier->answers)->toBe([]);
    });

    it('says the code was wrong when a code was typed', function (): void {
        security(['portcullis_do' => 'codes', 'portcullis_code' => '000000']);

        expect(Login::$shown?->get_error_message())->toBe('That code is not valid.');
    });

    it('still takes a typed code', function (): void {
        security();

        $page = security(['portcullis_do' => 'codes', 'portcullis_passkey' => '', 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        expect($page)->toContain('portcullis_codes')
            ->and($this->passkeyVerifier->answers)->toBe([]);
    });
});

/**
 * Posts what the browser answered with a passkey, as the sign-on screen sends it.
 *
 * @param  array<string, string>  $more
 */
function passkeySignIn(FakeLoginStep $step, string $answer, array $more = []): string
{
    return post('portcullis_2fa', ['portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $step->cookie), 'portcullis_do' => 'passkey', 'portcullis_passkey' => wp_slash($answer)] + $more);
}

describe('passkeys at sign-on', function (): void {
    beforeEach(function (): void {
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
        $this->factors->addPasskey(7, $this->key = new Passkey('credential', 'cose', 2, 'example.test', 'Phone', 0, null, ['hybrid']));
        $this->passkeyVerifier->counter = 3;
        $this->answer = (string) json_encode(['rawId' => Passkey::encode('credential'), 'note' => "it's \\ fine"]);
    });

    it('offers the passkeys of the account next to the code field', function (): void {
        signOn($this->user);

        $screen = codeScreen();
        preg_match('#<script type="application/json" id="portcullis_passkey_options">(.*?)</script>#', $screen, $found);
        $options = json_decode($found[1] ?? '', true);

        expect($screen)->toContain('data-ceremony="get"')->toContain('name="portcullis_code"')
            ->and($options['rpId'] ?? null)->toBe('example.test')
            ->and($options['allowCredentials'] ?? null)->toBe([['type' => 'public-key', 'id' => Passkey::encode('credential'), 'transports' => ['hybrid']]])
            ->and($this->factors->passkeyChallenge(7))->toStartWith('sign-in:'.hash('sha256', (string) $this->step->cookie).':');
    });

    it('keeps the code field first for an account with a code', function (): void {
        signOn($this->user);

        $screen = codeScreen();

        expect((int) strpos($screen, 'id="loginform"'))->toBeLessThan((int) strpos($screen, 'id="portcullis_passkey_form"'))
            ->and($screen)->not->toContain('data-first action')
            ->toContain('<label class="screen-reader-text" for="portcullis_code">Enter the 6-digit code</label>')
            ->toContain('required autofocus')
            ->toContain('<input type="submit" class="button button-primary button-large" style="width:100%" value="Verify">')
            ->toContain('<button type="button" id="portcullis_passkey_start" class="button button-large" style="width:100%" hidden>Use a passkey</button>')
            ->toContain('data-cancelled="No passkey was used. Try again, or type a code."')
            ->toContain('data-unsupported="This browser cannot use passkeys. Type a code instead."');
    });

    it('draws the button that signs with a passkey', function (): void {
        $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
        signOn($this->user);

        expect(preg_replace('/"challenge":"[A-Za-z0-9_-]+"/', '"challenge":"pinned"', pinned(codeScreen())))->toMatchSnapshot();
    });

    it('offers no passkey where it cannot be used', function (Closure $spoil): void {
        $spoil->call($this);
        signOn($this->user);

        expect(codeScreen())->not->toContain('portcullis_passkey_form')
            ->and($this->factors->passkeyChallenge(7))->toBeNull();
    })->with([
        'site browsers refuse them' => [function (): void {
            $this->relyingParty->party = null;
        }],
        'library missing' => [function (): void {
            $this->passkeyVerifier->available = false;
        }],
        'not among the allowed methods' => [function (): void {
            $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp';
        }],
        'no key for this address' => [function (): void {
            $this->relyingParty->party = PasskeyRelyingParty::at('https://other.test/wp-login.php');
        }],
        'a recovery code asked for' => [function (): void {
            $_GET = ['mode' => 'recovery'];
        }],
        'the overlay of an expired session' => [function (): void {
            $_REQUEST = ['interim-login' => '1'];
        }],
    ]);

    it('offers no passkey once wrong answers put the account on hold', function (): void {
        signOn($this->user);

        foreach (range(1, 6) as $ignored) {
            codeScreen('abc', (string) $this->step->cookie);
        }

        expect(shownErrors())->toBe(['portcullis_locked_out'])
            ->and(codeScreen())->not->toContain('portcullis_passkey_form');
    });

    it('opens the session on a passkey of the account, and says it was one', function (): void {
        $heard = signInReports();
        signOn($this->user);
        codeScreen();
        $this->clock->advance(10);

        passkeySignIn($this->step, $this->answer);

        expect(Login::$currentUser)->toBe(7)
            ->and($this->passkeyVerifier->answers)->toBe([$this->answer])
            ->and($this->passkeyVerifier->ceremonies[0]->origins)->toBe(['https://example.test'])
            ->and($this->factors->passkeys(7))->toEqual([$this->key->usedAt(3, $this->clock->now())])
            ->and($heard->getArrayCopy())->toBe([['passed', 7, 'passkey']])
            ->and(Login::$sessionData)->toBe(['session-1' => ['portcullis_second_factor' => true]])
            ->and($this->step->trusted)->toBe([]);
    });

    it('trusts the browser when asked to', function (): void {
        $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
        signOn($this->user);
        codeScreen();

        passkeySignIn($this->step, $this->answer, ['portcullis_trust' => '1']);

        expect(Login::$currentUser)->toBe(7)
            ->and($this->step->trusted[7][1] ?? null)->toBe($this->clock->now() + 30 * 86400);
    });

    it('counts each refused passkey once, as a wrong code', function (): void {
        $heard = signInReports();
        $this->passkeyVerifier->counter = null;
        signOn($this->user);
        codeScreen();

        $refused = passkeySignIn($this->step, $this->answer);

        expect(shownErrors())->toBe(['portcullis_passkey_rejected'])
            ->and(Login::$currentUser)->toBe(0)
            ->and($heard->getArrayCopy())->toBe([['failed', 7]])
            ->and($refused)->toContain('portcullis_passkey_form');

        foreach (range(1, 4) as $ignored) {
            passkeySignIn($this->step, $this->answer);
        }

        expect(shownErrors())->toBe(['portcullis_passkey_rejected'])
            ->and(Wp::$statuses)->toBe([]);

        passkeySignIn($this->step, $this->answer);

        expect(shownErrors())->toBe(['portcullis_locked_out'])
            ->and(Wp::$statuses)->toBe([429])
            ->and($this->passkeyVerifier->answers)->toHaveCount(5);
    });

    it('takes no passkey answer where passkeys are not offered, nor without the proof of the sign-on', function (): void {
        signOn($this->user);
        codeScreen();
        $this->relyingParty->party = null;

        passkeySignIn($this->step, $this->answer);
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
        post('portcullis_2fa', ['portcullis_do' => 'passkey', 'portcullis_passkey' => $this->answer]);

        expect(Login::$currentUser)->toBe(0)
            ->and($this->passkeyVerifier->answers)->toBe([])
            ->and(shownErrors())->toBe([]);
    });

    it('lets nobody in when the attempt cannot be counted', function (): void {
        signOn($this->user);
        unset(Wp::$hooks['login_form_portcullis_2fa']);
        ($this->screenCountingIn)(new ExplodingAttemptStore)->register();
        $log = (string) tempnam(sys_get_temp_dir(), 'portcullis');
        $previous = ini_set('error_log', $log);

        passkeySignIn($this->step, $this->answer);

        expect(shownErrors())->toBe(['portcullis_unavailable'])
            ->and(Login::$currentUser)->toBe(0)
            ->and((string) file_get_contents($log))->toContain('passkey not checked');

        ini_set('error_log', (string) $previous);
        unlink($log);
    });
});

it('checks an open session after the validators of core', function (): void {
    $registered = [];

    foreach (Wp::$hooks as $hook => $priorities) {
        foreach ($priorities as $priority => $callbacks) {
            foreach ($callbacks as [$callback, $arguments]) {
                if (is_array($callback) && $callback[0] === $this->guard) {
                    $registered[] = [$hook, $callback[1], $priority, $arguments];
                }
            }
        }
    }

    expect($registered)->toEqualCanonicalizing([
        ['auth_cookie_valid', 'noteCookie', 10, 2],
        ['determine_current_user', 'endOverdueSession', 30, 1],
    ]);
});

/**
 * Ada keeps her passkey `credential` of this site and the recovery code `ABCD-EFGH-JKLM-NPQR`, nothing else.
 */
function passkeysAlone(InMemorySecondFactorStore $factors, string $rpId = 'example.test'): void
{
    $factors->forget(7);
    $factors->addPasskey(7, new Passkey('credential', 'cose', 2, $rpId, 'Phone', 0));
    $factors->replaceRecoveryCodes(7, [(new WordPressRecoveryCodeHasher)->hash('ABCDEFGHJKLMNPQR')]);
}

describe('keeping only the passkeys', function (): void {
    beforeEach(function (): void {
        signedIn($this->user);
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
    });

    it('offers to keep only the passkeys to an account with a passkey of this site', function (Closure $arrange, bool $offered): void {
        $arrange->call($this);

        expect(str_contains(security(), 'value="passkeys_only"'))->toBe($offered);
    })->with([
        'without a passkey' => [function (): void {}, false],
        'with a passkey of another site' => [function (): void {
            $this->factors->addPasskey(7, new Passkey('elsewhere', 'cose', 0, 'other.example', 'Laptop', 0));
        }, false],
        'with a passkey of this site' => [function (): void {
            $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Laptop', 0));
        }, true],
        'with passkeys alone' => [function (): void {
            passkeysAlone($this->factors);
        }, false],
    ]);

    it('asks for a code, then takes the app away and keeps the recovery codes', function (): void {
        $this->factors->addPasskey(7, $key = new Passkey('one', 'cose', 0, 'example.test', 'Laptop', 0));
        $this->factors->replaceRecoveryCodes(7, ['hash']);

        security(['portcullis_do' => 'passkeys_only', 'portcullis_code' => '000000']);
        expect($this->factors->totpSecret(7))->not->toBeNull()
            ->and($this->events->heard)->toBe([]);

        $page = security(['portcullis_do' => 'passkeys_only', 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        expect(shownErrors())->toBe(['portcullis_passkeys_only'])
            ->and(Login::$shown?->get_error_message('portcullis_passkeys_only'))->toBe('Your passkeys now confirm your sign-ins, or a recovery code.')
            ->and($page)->toContain('Your passkeys protect your account.')
            ->and($page)->not->toContain('portcullis_codes')
            ->and($this->factors->totpSecret(7))->toBeNull()
            ->and($this->factors->passkeys(7))->toBe([$key])
            ->and($this->factors->recoveryCodeHashes(7))->toBe(['hash'])
            ->and($this->events->heard)->toBe([['codeMethodRemoved', 7, 'totp']]);
    });

    it('shows the new recovery codes when none was left', function (): void {
        $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Laptop', 0));

        $page = security(['portcullis_do' => 'passkeys_only', 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        expect($page)->toContain('portcullis_codes')
            ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10)
            ->and($this->events->heard)->toBe([['codeMethodRemoved', 7, 'totp'], ['recoveryCodesRenewed', 7]]);
    });

    it('does nothing for an account that may not keep only its passkeys', function (): void {
        $page = security(['portcullis_do' => 'passkeys_only', 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        expect($this->factors->totpSecret(7))->not->toBeNull()
            ->and($this->events->heard)->toBe([])
            ->and($page)->not->toContain('Your passkeys now confirm your sign-ins');
    });

    it('tells an account of passkeys alone how to change something, and offers an app', function (): void {
        passkeysAlone($this->factors);

        $page = security();

        expect($page)->toContain('Your passkeys protect your account.')
            ->toContain('To change something, type a recovery code.')
            ->toContain('<button type="submit" name="portcullis_do" value="app" class="button button-large" style="width:100%;margin-top:8px">Set up an authenticator app</button>')
            ->and($page)->not->toContain('Use an authenticator app instead')
            ->and($page)->not->toContain('value="passkeys_only"');
    });

    it('sets an app up for an account of passkeys alone, behind a recovery code', function (): void {
        passkeysAlone($this->factors);

        $page = security(['portcullis_do' => 'app', 'portcullis_code' => 'ABCD-EFGH-JKLM-NPQR']);

        expect($page)->toContain('Scan, then confirm')
            ->and($this->factors->recoveryCodeHashes(7))->toBe([]);
    });

    it('turns two-factor authentication off with the last passkey of an account of passkeys alone', function (): void {
        passkeysAlone($this->factors);

        $page = security(['portcullis_do' => 'passkey_remove:'.Passkey::encode('credential'), 'portcullis_code' => 'ABCD-EFGH-JKLM-NPQR']);

        expect($page)->toContain('Two-factor authentication is now off for your account.')
            ->and($this->factors->hasSecondFactor(7))->toBeFalse()
            ->and($this->factors->passkeys(7))->toBe([])
            ->and($this->events->heard)->toContain(['disabled', 7, false]);
    });

    it('removes a passkey of an account of passkeys alone that keeps another', function (): void {
        passkeysAlone($this->factors);
        $this->factors->addPasskey(7, new Passkey('other', 'cose', 0, 'example.test', 'Laptop', 0));

        security(['portcullis_do' => 'passkey_remove:'.Passkey::encode('other'), 'portcullis_code' => 'ABCD-EFGH-JKLM-NPQR']);

        expect(shownErrors())->toBe(['portcullis_passkey_removed'])
            ->and(array_map(static fn (Passkey $key): string => $key->id, $this->factors->passkeys(7)))->toBe(['credential'])
            ->and($this->events->heard)->not->toContain(['disabled', 7, false]);
    });

    it('refuses to remove the last passkey a required role relies on, without spending the code', function (): void {
        $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = 'administrator';
        $this->user->roles = ['administrator'];
        passkeysAlone($this->factors);

        $page = security(['portcullis_do' => 'passkey_remove:'.Passkey::encode('credential'), 'portcullis_code' => 'ABCD-EFGH-JKLM-NPQR']);

        expect(shownErrors())->toBe(['portcullis_passkey_last'])
            ->and(Login::$shown?->get_error_message('portcullis_passkey_last'))->toBe('Your role requires two-factor authentication: set up an authenticator app before you remove your last passkey.')
            ->and($page)->toContain('Your passkeys protect your account.')
            ->and($this->factors->passkeys(7))->toHaveCount(1)
            ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(1)
            ->and($this->events->heard)->toBe([]);
    });
});

describe('signing in with passkeys alone', function (): void {
    beforeEach(function (): void {
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
        passkeysAlone($this->factors);
        $this->passkeyVerifier->counter = 3;
        $this->answer = (string) json_encode(['rawId' => Passkey::encode('credential')]);
    });

    it('offers the passkey next to the field of recovery codes', function (): void {
        signOn($this->user);

        $screen = codeScreen();

        expect($screen)->toContain('data-ceremony="get"')
            ->toContain('Use a passkey')
            ->toContain('Confirm with a passkey of your account, or type one of the recovery codes you saved. Each code works once.')
            ->toContain('<label for="portcullis_code">Or type a recovery code</label>')
            ->and(shownErrors())->toBe([]);
    });

    it('puts the passkey first, as the main button, and the recovery codes under it', function (): void {
        $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
        signOn($this->user);

        $screen = codeScreen();
        $passkey = (int) strpos($screen, 'id="portcullis_passkey_form"');
        $codes = (int) strpos($screen, 'id="loginform"');
        $script = (int) strpos($screen, 'id="portcullis_passkey_options"');

        expect($passkey)->toBeGreaterThan(0)
            ->and($codes)->toBeGreaterThan($passkey)
            ->and($script)->toBeGreaterThan($codes)
            // The heading and the box to trust the browser belong to the passkey: a recovery code never trusts it.
            ->and(substr($screen, $passkey, $codes - $passkey))->toContain('data-first action=')
            ->toContain('>Use a passkey</h2>')
            ->toContain('name="portcullis_trust"')
            ->toContain('<button type="button" id="portcullis_passkey_start" class="button button-primary button-large" style="width:100%" hidden>Use a passkey</button>')
            ->toContain('data-cancelled="No passkey was used. Try again, or type a recovery code."')
            ->toContain('data-unsupported="This browser cannot use passkeys. Type a recovery code instead."')
            ->and($recovery = substr($screen, $codes, $script - $codes))->toContain('<input type="submit" class="button button-large" style="width:100%" value="Verify">')
            ->and($recovery)->not->toContain('portcullis_trust')
            ->and($recovery)->not->toContain('<h2')
            ->and($recovery)->not->toContain('autofocus')
            ->and(substr_count($screen, '<form '))->toBe(2);

        expect(preg_replace('/"challenge":"[A-Za-z0-9_-]+"/', '"challenge":"pinned"', pinned($screen)))->toMatchSnapshot();
    });

    it('makes the recovery codes the way on when no passkey can be used', function (): void {
        $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
        $this->relyingParty->party = null;
        signOn($this->user);

        $screen = codeScreen();

        expect($screen)->toContain('<form name="portcullisform" id="loginform" action="https://example.test/wp/wp-login.php?action=portcullis_2fa&amp;mode=recovery" method="post"><h2 style="font-size:18px;line-height:1.3;margin:0 0 8px">Use a passkey</h2>')
            ->toContain('<label for="portcullis_code">Enter a recovery code</label>')
            ->toContain('required autofocus')
            ->toContain('<input type="submit" class="button button-primary button-large" style="width:100%" value="Verify">')
            ->and($screen)->not->toContain('portcullis_trust')
            ->and($screen)->not->toContain('portcullis_passkey_form');
    });

    it('offers the passkey in the overlay of an expired session', function (): void {
        $_REQUEST = ['interim-login' => '1'];
        signOn($this->user);

        expect(codeScreen())->toContain('data-ceremony="get"');
    });

    it('trusts the browser after a passkey', function (): void {
        $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
        signOn($this->user);

        expect(codeScreen())->toContain('portcullis_trust');

        passkeySignIn($this->step, $this->answer, ['portcullis_trust' => '1']);

        expect(Login::$currentUser)->toBe(7)
            ->and($this->step->trusted[7][1] ?? null)->toBe($this->clock->now() + 30 * 86400);
    });

    it('never trusts the browser after a recovery code', function (): void {
        $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';

        signOnAndTrust($this->user, $this->step, 'ABCD-EFGH-JKLM-NPQR');

        expect($this->step->trusted)->toBe([])
            ->and(Login::$cookies)->toBe([])
            ->and($this->factors->recoveryCodeHashes(7))->toBe([]);
    });

    it('says the passkeys cannot be used where none answers', function (Closure $spoil): void {
        $spoil->call($this);
        signOn($this->user);

        $screen = codeScreen();

        expect(shownErrors())->toBe(['portcullis_unreadable'])
            ->and(Login::$shown?->get_error_message('portcullis_unreadable'))->toBe('Your passkeys cannot be used on this site at the moment. Use a recovery code, or ask an administrator to reset your second factor.')
            ->and($screen)->toContain('Use a passkey')
            ->and($screen)->not->toContain('data-ceremony="get"');
    })->with([
        'on a site browsers refuse passkeys to' => [function (): void {
            $this->relyingParty->party = null;
        }],
        'with a passkey of another site' => [function (): void {
            passkeysAlone($this->factors, 'other.example');
        }],
        'once the methods of the site leave passkeys out' => [function (): void {
            $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp,email';
        }],
    ]);
});

/**
 * Posts what the browser created to the setup of a first passkey during the sign-on.
 *
 * @param  array<string, string>  $more
 */
function firstPasskeyAnswer(FakeLoginStep $step, string $answer = '{"id":"new"}', array $more = []): string
{
    return post('portcullis_2fa', ['portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $step->cookie), 'portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => wp_slash($answer)] + $more);
}

/**
 * The options a page hands `navigator.credentials`, decoded.
 *
 * @return array<string, mixed>
 */
function passkeyOptionsIn(string $page): array
{
    preg_match('#<script type="application/json" id="portcullis_passkey_options">(.*?)</script>#', $page, $found);
    $options = json_decode($found[1] ?? '', true);

    return is_array($options) ? $options : [];
}

/**
 * The first recovery code a page shows.
 */
function firstCodeIn(string $page): string
{
    preg_match('#<li style="margin:0"><code>([^<]+)</code></li>#', $page, $found);

    return $found[1] ?? '';
}

describe('a passkey as the first second factor at sign-on', function (): void {
    beforeEach(function (): void {
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
        mustEnrol($this->user, $this->factors, '0');
    });

    it('sets a passkey up, shows its recovery codes before any session, then asks for it at the next sign-on', function (): void {
        signOn($this->user);

        expect(wizard($this->step, ''))->toContain('value="passkey_start"')->toContain('Use a passkey')
            ->toContain('A passkey confirms your sign-in with your fingerprint, face or device PIN.');

        $this->user->display_name = 'Ada Lovelace';
        $page = wizard($this->step, 'passkey_start');
        $options = passkeyOptionsIn($page);

        expect($options['user']['name'] ?? null)->toBe('ada')
            ->and($options['user']['displayName'] ?? null)->toBe('Ada Lovelace')
            ->and($options['rp']['name'] ?? null)->toBe('Bee & Co')
            ->and($page)->toContain('data-ceremony="create"')->toContain('value="passkey_confirm"')->toContain('name="portcullis_proof"')
            ->toContain('Choose another method')
            ->and($this->factors->passkeyChallenge(7))->toStartWith('enrol:'.hash('sha256', (string) $this->step->cookie).':')
            ->and($this->factors->passkeys(7))->toBe([]);

        // A session opened with the password alone before the role was required.
        Login::$sessions = ['session-1'];
        $codes = firstPasskeyAnswer($this->step, '{"id":"new"}', ['portcullis_passkey_name' => wp_slash('Ada\'s laptop')]);

        expect($codes)->toContain('Keep these recovery codes')
            ->toContain('They sign you in if you lose your passkey. Each one works once. They will not be shown again.')
            ->toContain('value="finish"')
            ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10)
            ->and($this->factors->passkeys(7))->toHaveCount(1)
            ->and($this->factors->passkeys(7)[0]->name)->toBe('Ada\'s laptop')
            ->and($this->factors->passkeys(7)[0]->rpId)->toBe('example.test')
            ->and($this->passkeyVerifier->answers)->toBe(['{"id":"new"}'])
            ->and(Login::$sessions)->toBe([])
            ->and(Login::$currentUser)->toBe(0)
            ->and($this->events->heard)->toBe([['enabled with passkey', 7]]);

        expect(wizard($this->step, ''))->toContain('Your account is protected')
            ->and(Login::$currentUser)->toBe(0);

        wizard($this->step, 'finish');
        expect(Login::$currentUser)->toBe(7);

        // The grace was over: the next sign-on asks for the passkey, not for a setup.
        Login::$currentUser = 0;
        ($this->nextRequest)();
        signOn($this->user);
        $screen = codeScreen();

        expect(Login::$currentUser)->toBe(0)
            ->and($screen)->toContain('data-ceremony="get"')
            ->toContain('<label for="portcullis_code">Or type a recovery code</label>')
            ->and($screen)->not->toContain('Protect your account');
    });

    it('names the person by login, and the key by default, when they have no name', function (): void {
        $this->user->display_name = '';
        signOn($this->user);

        expect(passkeyOptionsIn(wizard($this->step, 'passkey_start'))['user']['displayName'] ?? null)->toBe('ada');

        firstPasskeyAnswer($this->step);

        expect($this->factors->passkeys(7)[0]->name)->toBe('Passkey');
    });

    it('checks an empty answer when the field is missing', function (): void {
        signOn($this->user);
        wizard($this->step, 'passkey_start');

        post('portcullis_2fa', ['portcullis_proof' => hash_hmac('sha256', 'second-factor', (string) $this->step->cookie), 'portcullis_do' => 'passkey_confirm']);

        expect($this->passkeyVerifier->answers)->toBe(['']);
    });

    it('offers it in the overlay of an expired session, like the other methods', function (): void {
        $_REQUEST = ['interim-login' => '1'];
        signOn($this->user);

        expect(wizard($this->step, ''))->toContain('value="passkey_start"');
    });

    it('offers no passkey, and issues no challenge, where passkeys cannot work', function (Closure $spoil): void {
        $spoil->call($this);
        signOn($this->user);

        expect(wizard($this->step, ''))->not->toContain('passkey_start');

        $page = wizard($this->step, 'passkey_start');
        firstPasskeyAnswer($this->step);

        expect($page)->not->toContain('data-ceremony="create"')
            ->and($this->factors->passkeyChallenge(7))->toBeNull()
            ->and($this->passkeyVerifier->answers)->toBe([])
            ->and($this->factors->passkeys(7))->toBe([]);
    })->with([
        'on a site browsers refuse passkeys to' => [function (): void {
            $this->relyingParty->party = null;
        }],
        'without the library' => [function (): void {
            $this->passkeyVerifier->available = false;
        }],
        'once the methods of the site leave passkeys out' => [function (): void {
            $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp,email';
        }],
    ]);

    it('keeps nothing and shows no code when the answer is refused, and offers to try again', function (): void {
        signOn($this->user);
        wizard($this->step, 'passkey_start');
        $this->passkeyVerifier->created = null;

        $page = firstPasskeyAnswer($this->step);

        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and(Login::$shown?->get_error_message('portcullis_rejected'))->toBe('The passkey could not be added. Try again.')
            ->and($page)->toContain('data-ceremony="create"')
            ->and($page)->not->toContain('portcullis_codes')
            ->and($this->factors->passkeys(7))->toBe([])
            ->and($this->factors->recoveryCodeHashes(7))->toBe([])
            ->and($this->events->heard)->toBe([]);

        wizard($this->step, 'finish');
        expect(Login::$currentUser)->toBe(0);
    });

    it('checks no answer the sign-on was given no challenge for', function (): void {
        signOn($this->user);

        firstPasskeyAnswer($this->step);

        expect($this->passkeyVerifier->answers)->toBe([])
            ->and($this->factors->passkeys(7))->toBe([])
            ->and(shownErrors())->toBe(['portcullis_rejected']);
    });

    it('takes an answer once: replayed, it makes no new recovery codes', function (): void {
        signOn($this->user);
        wizard($this->step, 'passkey_start');
        firstPasskeyAnswer($this->step);
        $hashes = $this->factors->recoveryCodeHashes(7);

        $again = firstPasskeyAnswer($this->step);

        expect($again)->toContain('Your account is protected')
            ->and($again)->not->toContain('portcullis_codes')
            ->and($this->factors->recoveryCodeHashes(7))->toBe($hashes)
            ->and($this->passkeyVerifier->answers)->toHaveCount(1);
    });
});

describe('a passkey as the first second factor on the security screen', function (): void {
    beforeEach(function (): void {
        signedIn($this->user);
        $this->factors->forget(7);
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
    });

    it('asks for the password before issuing a challenge, then keeps the key and shows its codes', function (): void {
        expect(security())->toContain('value="start_passkey"')->toContain('Use a passkey')
            ->toContain('>Add a second check at sign-in with an authenticator app on your phone, or with a passkey. It takes about 2 minutes.</p>');

        $refused = security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 'wrong']);

        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and($refused)->toContain('portcullis_password')
            ->and($refused)->not->toContain('portcullis_passkey_options')
            ->and($this->factors->passkeyChallenge(7))->toBeNull();

        // The session alone gets no challenge: an answer finds none to be checked against.
        security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);

        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and(Login::$shown?->get_error_message('portcullis_rejected'))->toBe('The passkey could not be added. Type your password and try again.')
            ->and($this->passkeyVerifier->answers)->toBe([])
            ->and($this->factors->passkeys(7))->toBe([]);

        $this->user->display_name = 'Ada Lovelace';
        $page = security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);
        $options = passkeyOptionsIn($page);

        expect($options['user']['displayName'] ?? null)->toBe('Ada Lovelace')
            ->and($options['rp']['name'] ?? null)->toBe('Bee & Co')
            ->and($page)->toContain('data-ceremony="create"')->toContain('value="passkey_confirm"')->toContain('Back to my account')
            ->and($this->factors->passkeyChallenge(7))->toStartWith('enrol:'.hash('sha256', 'token-of-this-session').':');

        Login::$sessions = ['current', 'session-2'];
        $done = security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => wp_slash('{"id":"new"}'), 'portcullis_passkey_name' => wp_slash('Ada\'s laptop')]);

        expect($done)->toContain('Keep these recovery codes')->toContain('They sign you in if you lose your passkey.')->toContain('wp-admin/profile.php')
            ->and($this->passkeyVerifier->answers)->toBe(['{"id":"new"}'])
            ->and($this->factors->passkeys(7)[0]->name)->toBe('Ada\'s laptop')
            ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10)
            ->and(Login::$sessions)->toBe(['current'])
            ->and($this->events->heard)->toBe([['enabled with passkey', 7]]);

        // Replayed: the challenge is spent, and the account now protected makes no new codes.
        $hashes = $this->factors->recoveryCodeHashes(7);
        $again = security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => wp_slash('{"id":"new"}')]);

        expect($again)->not->toContain('portcullis_codes')
            ->and($this->factors->recoveryCodeHashes(7))->toBe($hashes)
            ->and($this->passkeyVerifier->answers)->toHaveCount(1);
    });

    it('names the person by login, and the key by default, when they have no name', function (): void {
        $this->user->display_name = '';

        expect(passkeyOptionsIn(security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']))['user']['displayName'] ?? null)->toBe('ada');

        security(['portcullis_do' => 'passkey_confirm']);

        expect($this->passkeyVerifier->answers)->toBe([''])
            ->and($this->factors->passkeys(7)[0]->name)->toBe('Passkey');
    });

    it('keeps nothing and shows no code when the answer is refused, and asks for the password again', function (): void {
        security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);
        $this->passkeyVerifier->created = null;

        $page = security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);

        expect(shownErrors())->toBe(['portcullis_rejected'])
            ->and($page)->toContain('portcullis_password')
            ->and($page)->not->toContain('portcullis_codes')
            ->and($this->factors->passkeys(7))->toBe([])
            ->and($this->factors->recoveryCodeHashes(7))->toBe([]);

        $this->passkeyVerifier->created = new Passkey('credential', 'cose', 0, 'ignored', '', 0);
        security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);

        expect($this->passkeyVerifier->answers)->toHaveCount(1)
            ->and($this->factors->passkeys(7))->toBe([]);
    });

    it('takes no passkey from a post without its nonce', function (): void {
        security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);

        post('portcullis_security', ['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);

        expect($this->passkeyVerifier->answers)->toBe([]);
    });

    it('offers no passkey, and issues no challenge, where passkeys cannot work', function (Closure $spoil): void {
        $spoil->call($this);

        expect(security())->not->toContain('start_passkey')
            ->toContain('>Add a second check at sign-in with an authenticator app on your phone. It takes about 2 minutes.</p>');

        $page = security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);

        expect($page)->not->toContain('data-ceremony="create"')
            ->and($this->factors->passkeyChallenge(7))->toBeNull();
    })->with([
        'on a site browsers refuse passkeys to' => [function (): void {
            $this->relyingParty->party = null;
        }],
        'without the library' => [function (): void {
            $this->passkeyVerifier->available = false;
        }],
        'once the methods of the site leave passkeys out' => [function (): void {
            $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp,email';
        }],
    ]);

    it('falls under the rule of the last passkey a required role relies on', function (): void {
        $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = 'administrator';
        $this->user->roles = ['administrator'];
        security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);
        $code = firstCodeIn(security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']));

        $page = security(['portcullis_do' => 'passkey_remove:'.Passkey::encode('credential'), 'portcullis_code' => $code]);

        expect($code)->not->toBe('')
            ->and(shownErrors())->toBe(['portcullis_passkey_last'])
            ->and($page)->toContain('Your passkeys protect your account.')
            ->and($this->factors->passkeys(7))->toHaveCount(1)
            ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10);
    });
});

it('gives a protected account no recovery codes through the setup of a first passkey', function (): void {
    signedIn($this->user);
    $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
    $this->factors->replaceRecoveryCodes(7, ['kept']);
    security(['portcullis_do' => 'passkey_add', 'portcullis_code' => nextCode($this->clock, $this->secret)]);
    $challenge = $this->factors->passkeyChallenge(7);

    $page = security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);

    expect($page)->not->toContain('data-ceremony="create"')
        ->and($this->factors->passkeyChallenge(7))->toBe($challenge);

    $page = security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);

    expect(shownErrors())->toBe(['portcullis_passkey_added'])
        ->and($page)->not->toContain('portcullis_codes')
        ->and($this->factors->recoveryCodeHashes(7))->toBe(['kept']);
});

/**
 * Turns codes by email on for Ada while the request runs, as another request
 * setting a second factor up at the same time would.
 */
function protectedMeanwhile(InMemorySecondFactorStore $factors): void
{
    add_filter('pollora/portcullis/second_factor_methods', function (array $methods) use ($factors): array {
        $factors->enableEmail(7);

        return $methods;
    });
}

it('starts the sign-on again when a second factor was set up meanwhile, rather than issue a challenge', function (): void {
    $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
    mustEnrol($this->user, $this->factors, '0');
    signOn($this->user);
    protectedMeanwhile($this->factors);

    wizard($this->step, 'passkey_start');

    expect($this->step->sentTo)->toBe('https://example.test/wp/wp-login.php')
        ->and($this->factors->passkeyChallenge(7))->toBeNull();
});

it('shows the security of the account when a second factor was set up meanwhile, rather than issue a challenge', function (): void {
    signedIn($this->user);
    $this->factors->forget(7);
    $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
    protectedMeanwhile($this->factors);

    $page = security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);

    expect($page)->toContain('Codes sent by email protect your account.')
        ->and($page)->not->toContain('data-ceremony="create"')
        ->and($this->factors->passkeyChallenge(7))->toBeNull();
});

/**
 * Builds the screens again, as a site would without the optional passkey services.
 */
function withoutPasskeyServices(Closure $screenCountingIn): void
{
    unset(Wp::$hooks['login_form_portcullis_2fa'], Wp::$hooks['login_form_portcullis_security'], Wp::$hooks['show_user_profile']);
    $screenCountingIn(new InMemoryAttemptStore, true)->register();
}

describe('screens of passkeys where they cannot be used', function (): void {
    beforeEach(function (): void {
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
        $this->factors->addPasskey(7, new Passkey('credential', 'cose', 0, 'example.test', 'Phone', 0));
    });

    it('takes no change to the passkeys of an account, nor turns anything off, once the site refuses them', function (string $asked): void {
        signedIn($this->user);
        $this->relyingParty->party = null;

        $page = security(['portcullis_do' => $asked, 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        expect(shownErrors())->toBe([])
            ->and($page)->not->toContain('portcullis_passkey_options')
            ->and($this->factors->passkeys(7))->toHaveCount(1)
            ->and($this->factors->hasSecondFactor(7))->toBeTrue()
            ->and($this->factors->passkeyChallenge(7))->toBeNull()
            ->and($this->events->heard)->toBe([]);
    })->with([
        'adding one' => ['passkey_add'],
        'removing one' => ['passkey_remove:'.Passkey::encode('credential')],
        'keeping only them' => ['passkeys_only'],
        'confirming one' => ['passkey_confirm'],
    ]);

    it('offers nothing of passkeys on a site built without them', function (string $asked): void {
        withoutPasskeyServices($this->screenCountingIn);
        signedIn($this->user);

        expect(security())->not->toContain('passkey_add');

        $page = security(['portcullis_do' => $asked, 'portcullis_code' => nextCode($this->clock, $this->secret)]);

        expect(shownErrors())->toBe([])
            ->and($page)->not->toContain('portcullis_passkey_options')
            ->and($this->factors->passkeys(7))->toHaveCount(1)
            ->and($this->factors->hasSecondFactor(7))->toBeTrue()
            ->and($this->events->heard)->toBe([]);
    })->with([
        'adding one' => ['passkey_add'],
        'removing one' => ['passkey_remove:'.Passkey::encode('credential')],
        'keeping only them' => ['passkeys_only'],
        'confirming one' => ['passkey_confirm'],
    ]);

    it('signs nobody in with a passkey on a site built without them', function (): void {
        withoutPasskeyServices($this->screenCountingIn);
        signOn($this->user);

        expect(codeScreen())->not->toContain('data-ceremony');

        passkeySignIn($this->step, '{"rawId":"'.Passkey::encode('credential').'"}');

        expect(Login::$currentUser)->toBe(0)
            ->and($this->passkeyVerifier->answers)->toBe([]);
    });

    it('offers no first passkey on a site built without them', function (): void {
        withoutPasskeyServices($this->screenCountingIn);
        mustEnrol($this->user, $this->factors, '0');
        signOn($this->user);

        expect(wizard($this->step, ''))->not->toContain('passkey_start')
            ->and(wizard($this->step, 'passkey_start'))->not->toContain('data-ceremony="create"');

        firstPasskeyAnswer($this->step);

        expect($this->passkeyVerifier->answers)->toBe([])
            ->and($this->factors->passkeys(7))->toBe([]);

        signedIn($this->user);

        expect(security())->not->toContain('start_passkey')
            ->and(security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']))->not->toContain('data-ceremony="create"');

        security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);

        expect($this->passkeyVerifier->answers)->toBe([])
            ->and($this->factors->passkeys(7))->toBe([]);
    });
});

/**
 * A page that creates a passkey, with what changes on every run pinned.
 */
function pinnedCeremony(string $page): string
{
    return (string) preg_replace(['/"challenge":"[A-Za-z0-9_-]+"/', '/"user":\{"id":"[A-Za-z0-9_-]+"/'], ['"challenge":"pinned"', '"user":{"id":"pinned"'], pinned($page));
}

describe('the first passkey on the security screen, step by step', function (): void {
    beforeEach(function (): void {
        signedIn($this->user);
        $this->factors->forget(7);
        $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
    });

    it('draws the setup, the page that creates the passkey, and its recovery codes', function (): void {
        $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp,email,passkey';

        expect(pinned(security()))->toMatchSnapshot()
            ->and(shownErrors())->toBe([]);

        $page = security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);

        expect(pinnedCeremony($page))->toMatchSnapshot();

        $done = security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => wp_slash('{"id":"new"}'), 'portcullis_passkey_name' => 'Laptop']);

        expect(pinned($done))->toMatchSnapshot();
    });

    it('sets codes by email up when they are chosen, even where a passkey could be', function (): void {
        $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp,email,passkey';

        $page = security(['portcullis_do' => 'start_email', 'portcullis_password' => 's3cret']);

        expect($page)->not->toContain('data-ceremony="create"')
            ->and($this->factors->passkeyChallenge(7))->toBeNull()
            ->and($this->mailbox->received)->toHaveCount(1);
    });

    it('draws the setup again where no passkey can be created, whatever the post asks', function (): void {
        $this->relyingParty->party = null;

        $page = security(['portcullis_do' => 'start_passkey', 'portcullis_password' => 's3cret']);

        expect(shownErrors())->toBe([])
            ->and($page)->toContain('>Add a second check at sign-in with an authenticator app on your phone. It takes about 2 minutes.</p>')
            ->and($this->mailbox->received)->toBe([])
            ->and($this->factors->hasSecondFactor(7))->toBeFalse();

        $confirmed = security(['portcullis_do' => 'passkey_confirm', 'portcullis_passkey' => '{}']);

        expect($confirmed)->toContain('name="portcullis_password"')
            ->and($this->passkeyVerifier->answers)->toBe([]);
    });
});

it('draws the setup of a first passkey at sign-on, with the way back to the other methods', function (): void {
    $this->relyingParty->party = PasskeyRelyingParty::at('https://example.test/wp/wp-login.php');
    mustEnrol($this->user, $this->factors, '0');
    signOn($this->user);

    $page = wizard($this->step, 'passkey_start');

    expect($page)->toEndWith('<p id="nav"><a href="https://example.test/wp/wp-login.php?action=portcullis_2fa">Choose another method</a></p>')
        ->and(pinnedCeremony($page))->toMatchSnapshot();
});
