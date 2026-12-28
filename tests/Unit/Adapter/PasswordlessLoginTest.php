<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\PasswordlessLogin;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorLoginGate;
use Pollora\Portcullis\Adapter\Out\WebAuthn\LibraryPasskeyVerifier;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\KeyedCodeHasher;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\AnonymousPasskeyChallenges;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\SignInWithoutPassword;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\ExplodingAttemptStore;
use Pollora\Portcullis\Tests\Support\FakeLoginStep;
use Pollora\Portcullis\Tests\Support\FakePasskeyLoginToken;
use Pollora\Portcullis\Tests\Support\FixedPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAnonymousChallengeStore;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemoryPendingLoginStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\RecordingMailbox;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\SoftwareAuthenticator;
use Pollora\Portcullis\Tests\Support\SwitchablePasswordlessSetting;
use Pollora\Portcullis\Tests\Support\Wp;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

require_once __DIR__.'/../../Support/php-subprocess.php';

const PASSWORDLESS_SECRET = 'a-secret-long-enough-for-the-passwordless-step';

beforeEach(function (): void {
    $_ENV['PORTCULLIS_2FA'] = 'true';
    $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp,passkey';
    $_REQUEST = $_POST = $_GET = [];
    Wp::$hooks = [];

    $this->clock = new FrozenClock(1_000_000);
    $this->factors = new InMemorySecondFactorStore;
    $this->anonymous = new InMemoryAnonymousChallengeStore;
    $this->token = new FakePasskeyLoginToken;
    $this->party = PasskeyRelyingParty::at('https://example.com/wp-login.php') ?? throw new RuntimeException('No relying party.');
    $this->setting = new SwitchablePasswordlessSetting;
    $this->attempts = new InMemoryAttemptStore;
    $hooks = new WordPressHookRegistrar;
    $policy = new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings]);
    $this->requirement = new SecondFactorRequirement($policy, $this->factors, $this->clock);
    $this->verify = new VerifySecondFactor($this->factors, new SodiumSecretCipher(PASSWORDLESS_SECRET), new WordPressRecoveryCodeHasher, $this->attempts, new DeriveSubjects(PASSWORDLESS_SECRET), $this->clock, new RecordingSecondFactorEvents, new EmailCodes($this->factors, new KeyedCodeHasher(PASSWORDLESS_SECRET), new RecordingMailbox, $this->clock), new FilteredSecondFactorMethods($hooks));
    $this->signIn = new SignInWithoutPassword($this->factors, $this->factors, new LibraryPasskeyVerifier, new AnonymousPasskeyChallenges($this->anonymous, $this->clock), $this->clock);
    $this->login = fn (?FixedPasskeyRelyingParty $party = null, ?VerifySecondFactor $verify = null): PasswordlessLogin => new PasswordlessLogin($this->signIn, $verify ?? $this->verify, $party ?? new FixedPasskeyRelyingParty($this->party), $this->requirement, $this->token, $this->setting, $hooks, function (int $userId): void {
        $this->gate->notePasskey($userId);
    });
    $this->gate = new SecondFactorLoginGate($this->requirement, new PendingLogins(new InMemoryPendingLoginStore, $this->clock), new FakeLoginStep, $this->clock, $hooks, new TrustedBrowsers($this->factors, $policy, $this->clock));
    ($this->login)()->register();

    $this->user = new WP_User(7, 'ada');
    Wp::$usersById[7] = $this->user;

    // A key a software authenticator really made, on the account.
    $this->authenticator = new SoftwareAuthenticator;
    $this->authenticator->likeBrowsers = true;
    $registered = random_bytes(32);
    $made = (new LibraryPasskeyVerifier)->register($this->authenticator->create($registered, 'example.com'), $this->party->ceremony($registered), $this->factors->passkeyUserHandle(7)) ?? throw new RuntimeException('Not registered.');
    $this->factors->addPasskey(7, new Passkey($made->id, $made->publicKey, 0, 'example.com', 'Laptop', 10, null, [], '', true));

    // The page, then the browser's answer, as one sign-in does.
    $this->ask = function (): string {
        $given = $this->signIn->options($this->party);
        $this->token->give($given['token'], 0);

        return (string) Passkey::decode($given['options']['challenge']);
    };
    $this->post = function (string $answer): void {
        $_POST[PasswordlessLogin::FIELD] = addslashes($answer);
    };
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $GLOBALS['pagenow'] = 'wp-login.php';
    $this->attempt = fn (): mixed => apply_filters('authenticate', null, '', '');
});

afterEach(function (): void {
    unset($_ENV['PORTCULLIS_2FA'], $_ENV['PORTCULLIS_2FA_METHODS']);
    $_REQUEST = $_POST = $_GET = [];
    Login::$ajax = false;
    unset($_SERVER['REQUEST_METHOD'], $GLOBALS['pagenow']);
});

it('signs the account in, with no login and no password, and marks the session as opened after a second factor', function (): void {
    $challenge = ($this->ask)();
    ($this->post)($this->authenticator->get($challenge, 'example.com', $this->factors->passkeyUserHandle(7)));

    $result = ($this->attempt)();

    expect($result)->toBe($this->user)
        ->and($this->token->cookie)->toBeNull()
        ->and($this->factors->passkeys(7)[0]->counter)->toBe(1)
        ->and(Wp::$hooks['attach_session_information'] ?? [])->not->toBe([]);
});

it('tells the sign-in as a second factor passed by passkey, and survives a listener that fails', function (): void {
    $told = [];
    add_action('pollora/portcullis/second_factor_passed', function (int $userId, string $method) use (&$told): void {
        $told[] = [$userId, $method];
    }, 5, 2);
    add_action('pollora/portcullis/second_factor_passed', function (int $userId, string $method): void {
        throw new RuntimeException('a listener that fails for '.$userId.' by '.$method);
    }, 10, 2);
    $log = ini_set('error_log', '/dev/null');

    $challenge = ($this->ask)();
    ($this->post)($this->authenticator->get($challenge, 'example.com', $this->factors->passkeyUserHandle(7)));

    expect(($this->attempt)())->toBe($this->user)
        ->and($told)->toBe([[7, 'passkey']]);

    ini_set('error_log', (string) $log);
});

it('tells nothing when the passkey is refused', function (): void {
    $told = 0;
    add_action('pollora/portcullis/second_factor_passed', function (int $userId, string $method) use (&$told): void {
        $told += $userId > 0 && $method !== '' ? 1 : 0;
    }, 10, 2);

    $challenge = ($this->ask)();
    ($this->post)($this->authenticator->get($challenge, 'example.com', 'another-handle'));

    expect(($this->attempt)())->toBeInstanceOf(WP_Error::class)
        ->and($told)->toBe(0);
});

it('tells a second factor failed when a key of the account does not prove the person, and survives a listener that fails', function (): void {
    $told = [];
    add_action('pollora/portcullis/second_factor_failed', function (int $userId, string $method) use (&$told): void {
        $told[] = [$userId, $method];
    }, 5, 2);
    add_action('pollora/portcullis/second_factor_failed', function (): void {
        throw new RuntimeException('a listener that fails');
    }, 10, 1);
    $log = ini_set('error_log', '/dev/null');

    ($this->ask)();
    // The right key, but it signed another challenge than the one asked.
    ($this->post)($this->authenticator->get('not-the-challenge', 'example.com', $this->factors->passkeyUserHandle(7)));

    expect(($this->attempt)())->toBeInstanceOf(WP_Error::class)
        ->and($told)->toBe([[7, 'passkey']]);

    ini_set('error_log', (string) $log);
});

it('tells no failure for a key nobody knows, so that nothing marks an account a stranger names', function (): void {
    $told = 0;
    add_action('pollora/portcullis/second_factor_failed', function () use (&$told): void {
        $told++;
    }, 10, 1);

    $challenge = ($this->ask)();
    ($this->post)($this->authenticator->get($challenge, 'example.com', 'another-handle'));

    expect(($this->attempt)())->toBeInstanceOf(WP_Error::class)
        ->and($told)->toBe(0);
});

it('owes no second factor when the form also carried a password, as a password manager fills it', function (): void {
    $this->gate->register();
    $challenge = ($this->ask)();
    ($this->post)($this->authenticator->get($challenge, 'example.com', $this->factors->passkeyUserHandle(7)));

    expect(apply_filters('authenticate', null, 'ada', 'autofilled'))->toBe($this->user)
        ->and($this->gate->holdCookies(true, 0, 0, 7))->toBeTrue();

    // The next attempt of the same request proves nothing by itself.
    apply_filters('authenticate', $this->user, 'ada', 'correct horse');

    expect($this->gate->holdCookies(true, 0, 0, 7))->toBeFalse();
});

it('does nothing for a form that carries no answer, or an empty one', function (?string $answer): void {
    ($this->ask)();

    if ($answer !== null) {
        $_POST[PasswordlessLogin::FIELD] = $answer;
    }

    expect(($this->attempt)())->toBeNull()
        ->and($this->token->cookie)->not->toBeNull();
})->with([[null], ['']]);

it('does not look at an attempt another handler has already judged', function (): void {
    ($this->ask)();
    ($this->post)('{}');
    $error = new WP_Error('incorrect_password', 'wrong');

    expect(apply_filters('authenticate', $error, 'ada', 'wrong'))->toBe($error)
        ->and($this->token->cookie)->not->toBeNull();
});

it('does not read an answer the site did not allow, or one that cannot be answered', function (string $case): void {
    ($this->ask)();
    ($this->post)('{}');

    $this->setting->on = $case !== 'switched off';
    Login::$ajax = $case === 'ajax';

    expect(($this->attempt)())->toBeNull()
        ->and($this->token->cookie)->not->toBeNull();
})->with(['switched off', 'ajax']);

it('does not read an answer posted to a page that is not the login form, or fetched', function (string $page, string $method): void {
    ($this->ask)();
    ($this->post)('{}');
    $GLOBALS['pagenow'] = $page;
    $_SERVER['REQUEST_METHOD'] = $method;

    expect(($this->attempt)())->toBeNull()
        ->and($this->token->cookie)->not->toBeNull();
})->with([['index.php', 'POST'], ['wp-login.php', 'GET'], ['', 'POST']]);

it('lets a plugin refuse an account a passkey proved, as it does for a password', function (): void {
    $challenge = ($this->ask)();
    ($this->post)($this->authenticator->get($challenge, 'example.com', $this->factors->passkeyUserHandle(7)));
    add_filter('wp_authenticate_user', static fn (mixed $user, mixed $password): WP_Error => new WP_Error('pending', 'Your account is waiting for approval.'), 10, 2);

    $result = ($this->attempt)();

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_codes())->toBe(['pending'])
        ->and(Wp::$hooks['attach_session_information'] ?? [])->toBe([]);
});

it('does not read an answer sent to the XML-RPC or REST API', function (string $constant): void {
    $run = runInSubprocess("define('{$constant}', true); require \$root.'/tests/Support/passwordless-api-request.php';");

    expect($run['stdout'])->toBe('NULL');
})->with(['XMLRPC_REQUEST', 'REST_REQUEST']);

it('refuses with the one error, whatever the reason, and spends the token', function (string $case): void {
    $challenge = ($this->ask)();
    $handle = $this->factors->passkeyUserHandle(7);
    $answer = $this->authenticator->get($challenge, 'example.com', $handle);
    $login = null;

    switch ($case) {
        case 'no token in the browser':
            $this->token->forget();
            break;
        case 'a token that was never given':
            $this->token->give(str_repeat('a', 64), 0);
            break;
        case 'an answer that is not one':
            $answer = 'nope';
            break;
        case 'an answer to another challenge':
            $answer = $this->authenticator->get(random_bytes(32), 'example.com', $handle);
            break;
        case 'a handle that is not the account\'s':
            $answer = $this->authenticator->get($challenge, 'example.com', random_bytes(32));
            break;
        case 'another domain':
            $login = ($this->login)(new FixedPasskeyRelyingParty(PasskeyRelyingParty::at('https://other.example/wp-login.php')));
            break;
        case 'no domain to sign for':
            $login = ($this->login)(new FixedPasskeyRelyingParty(null));
            break;
        case 'an account that is gone':
            unset(Wp::$usersById[7]);
            break;
    }

    ($this->post)($answer);
    Wp::$hooks = [];
    ($login ?? ($this->login)())->register();

    $result = ($this->attempt)();

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_codes())->toBe(['authentication_failed'])
        ->and($this->token->cookie)->toBeNull();

    // An account that is gone has nothing left to keep; for the others, nothing was used.
    if ($case !== 'an account that is gone') {
        expect($this->factors->passkeys(7)[0]->counter)->toBe(0);
    }
})->with([
    'no token in the browser', 'a token that was never given', 'an answer that is not one', 'an answer to another challenge',
    'a handle that is not the account\'s', 'another domain', 'no domain to sign for', 'an account that is gone',
]);

it('refuses an answer replayed, with the token it was given for', function (): void {
    $challenge = ($this->ask)();
    $answer = $this->authenticator->get($challenge, 'example.com', $this->factors->passkeyUserHandle(7));
    ($this->post)($answer);

    expect(($this->attempt)())->toBe($this->user);

    $this->token->give(array_key_first($this->anonymous->values) ?? str_repeat('b', 64), 0);

    expect(($this->attempt)())->toBeInstanceOf(WP_Error::class)
        ->and($this->factors->passkeys(7)[0]->counter)->toBe(1);
});

it('counts wrong answers of an account like wrong codes, and locks it out', function (): void {
    for ($i = 0; $i < 10; $i++) {
        $challenge = ($this->ask)();
        ($this->post)($this->authenticator->get($challenge, 'example.com', random_bytes(32)));
        $handle = $this->factors->passkeyUserHandle(7);
        // Right account and key, wrong signature: the challenge is another one.
        ($this->post)($this->authenticator->get(random_bytes(32), 'example.com', $handle));
        ($this->attempt)();
    }

    $challenge = ($this->ask)();
    ($this->post)($this->authenticator->get($challenge, 'example.com', $this->factors->passkeyUserHandle(7)));

    expect(($this->attempt)())->toBeInstanceOf(WP_Error::class)
        ->and($this->verify->isLockedOut(7))->toBeTrue();
});

it('refuses, and does not open a session, when the attempts cannot be counted', function (): void {
    $verify = new VerifySecondFactor($this->factors, new SodiumSecretCipher(PASSWORDLESS_SECRET), new WordPressRecoveryCodeHasher, new ExplodingAttemptStore, new DeriveSubjects(PASSWORDLESS_SECRET), $this->clock, new RecordingSecondFactorEvents, new EmailCodes($this->factors, new KeyedCodeHasher(PASSWORDLESS_SECRET), new RecordingMailbox, $this->clock), new FilteredSecondFactorMethods(new WordPressHookRegistrar));
    Wp::$hooks = [];
    ($this->login)(null, $verify)->register();
    $challenge = ($this->ask)();
    ($this->post)($this->authenticator->get($challenge, 'example.com', $this->factors->passkeyUserHandle(7)));

    $result = ($this->attempt)();

    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_codes())->toBe(['authentication_failed']);
});
