<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorForm;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorLoginGate;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorScreen;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorPolicy;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\ActivateTotp;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\GenerateRecoveryCodes;
use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Model\Totp;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Tests\Support\ExplodingAttemptStore;
use Pollora\Portcullis\Tests\Support\FakeLoginStep;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemoryPendingLoginStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\ResponseSent;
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
    $this->secret = TotpSecret::fromBytes('12345678901234567890');
    $cipher = new SodiumSecretCipher(LOGIN_SECRET);
    $hooks = new WordPressHookRegistrar;
    $this->pending = new PendingLogins($this->logins, $this->clock);

    $this->gate = new SecondFactorLoginGate(new SecondFactorRequirement(new EnvironmentTwoFactorPolicy, $this->factors), $this->pending, $this->step, $this->clock, $hooks);
    $this->gate->register();

    $this->screenCountingIn = fn (AttemptStorePort $attempts): SecondFactorScreen => new SecondFactorScreen(
        $this->pending,
        new VerifySecondFactor($this->factors, $cipher, new WordPressRecoveryCodeHasher, $attempts, new DeriveSubjects(LOGIN_SECRET), $this->clock),
        $this->step,
        new SecondFactorForm,
        $hooks,
    );
    ($this->screenCountingIn)(new InMemoryAttemptStore)->register();

    $this->user = new WP_User(7, 'ada');
    $this->user->user_pass = 'hash-of-the-password';
    Wp::$usersById[7] = $this->user;
    Login::$editors = ['ada'];

    // Enrolled one period ago, so that the current code is still unused.
    (new ActivateTotp($this->factors, $cipher, $this->clock))->activate(7, $this->secret, Totp::codeAt($this->secret, intdiv($this->clock->now(), 30) - 1));
});

afterEach(function (): void {
    unset($_ENV['PORTCULLIS_2FA']);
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
    'after an application password' => [function (): void {
        do_action('application_password_did_authenticate', $this->user, []);
    }],
    'for the user already signed in' => [function (): void {
        Login::$currentUser = 7;
    }],
]);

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
