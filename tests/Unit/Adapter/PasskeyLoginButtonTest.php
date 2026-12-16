<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\PasskeyLoginButton;
use Pollora\Portcullis\Adapter\In\WordPress\PasswordlessLogin;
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
use Pollora\Portcullis\Application\Service\LimitPasskeyChallenges;
use Pollora\Portcullis\Application\Service\ResolveClientIp;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\SignInWithoutPassword;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\ThrottlePolicy;
use Pollora\Portcullis\Domain\Model\ThrottleSettings;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Port\Out\ClientAddressPort;
use Pollora\Portcullis\Tests\Support\ExplodingAttemptStore;
use Pollora\Portcullis\Tests\Support\FakeLoginStep;
use Pollora\Portcullis\Tests\Support\FakePasskeyLoginToken;
use Pollora\Portcullis\Tests\Support\FixedPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAnonymousChallengeStore;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingMailbox;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\ResponseSent;
use Pollora\Portcullis\Tests\Support\SwitchablePasswordlessSetting;
use Pollora\Portcullis\Tests\Support\Wp;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

beforeEach(function (): void {
    $_ENV['PORTCULLIS_2FA'] = 'true';
    $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp,passkey';
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_PORTCULLIS'] = 'passkey';
    $GLOBALS['pagenow'] = 'wp-login.php';
    Wp::$hooks = [];

    $this->clock = new FrozenClock(1_000_000);
    $this->anonymous = new InMemoryAnonymousChallengeStore;
    $this->token = new FakePasskeyLoginToken;
    $this->step = new FakeLoginStep;
    $this->setting = new SwitchablePasswordlessSetting;
    $secret = str_repeat('s', 40);
    $factors = new InMemorySecondFactorStore;
    $hooks = new WordPressHookRegistrar;
    $requirement = new SecondFactorRequirement(new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings]), $factors, $this->clock);
    $verify = new VerifySecondFactor($factors, new SodiumSecretCipher($secret), new WordPressRecoveryCodeHasher, new InMemoryAttemptStore, new DeriveSubjects($secret), $this->clock, new RecordingSecondFactorEvents, new EmailCodes($factors, new KeyedCodeHasher($secret), new RecordingMailbox, $this->clock), new FilteredSecondFactorMethods($hooks));
    $signIn = new SignInWithoutPassword($factors, $factors, new LibraryPasskeyVerifier, new AnonymousPasskeyChallenges($this->anonymous, $this->clock), $this->clock);
    $login = new PasswordlessLogin($signIn, $verify, new FixedPasskeyRelyingParty(PasskeyRelyingParty::at('https://example.com/wp-login.php')), $requirement, $this->token, $this->setting, $hooks, static function (): void {});
    $address = new class implements ClientAddressPort
    {
        public function remoteAddress(): string
        {
            return '203.0.113.7';
        }

        public function forwardedFor(): ?string
        {
            return null;
        }
    };
    $this->button = function (?AttemptStorePort $store = null) use ($signIn, $login, $address, $secret, $hooks): PasskeyLoginButton {
        $settings = new ThrottleSettings(ThrottlePolicy::defaults(), [], [], $secret, true);

        return new PasskeyLoginButton($login, $signIn, new LimitPasskeyChallenges($store ?? new InMemoryAttemptStore, new DeriveSubjects($secret), new ResolveClientIp, $address, $this->clock, $settings), $this->token, $this->step, $this->clock, $hooks);
    };

    // What the endpoint answers: the status and the body.
    $this->ask = function (PasskeyLoginButton $button): array {
        ob_start();

        try {
            $button->options();
        } catch (ResponseSent) {
        } finally {
            $body = (string) ob_get_clean();
        }

        return [end(Wp::$statuses), json_decode($body, true)];
    };
    $this->render = function (): string {
        ($this->button)()->register();
        ob_start();
        do_action('login_form');

        return (string) ob_get_clean();
    };
});

afterEach(function (): void {
    unset($_ENV['PORTCULLIS_2FA'], $_ENV['PORTCULLIS_2FA_METHODS'], $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_PORTCULLIS'], $GLOBALS['pagenow']);
});

it('adds a hidden button, the empty answer field and the script to the login form, with no challenge', function (): void {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $html = ($this->render)();

    expect($html)->toContain('id="portcullis_passwordless"')
        ->toContain('action=portcullis_passkey_options')
        ->toContain('name="'.PasswordlessLogin::FIELD.'" value=""')
        ->toContain('Sign in with a passkey')
        ->toContain('<script>')
        ->and(str_contains($html, '"challenge"'))->toBeFalse()
        ->and(count($this->anonymous->values))->toBe(0);
});

it('adds nothing where a passkey cannot open a session', function (Closure $change): void {
    $change($this);

    expect(($this->render)())->toBe('');
})->with([
    'the site does not allow it' => [fn ($test) => $test->setting->on = false],
    'passkeys are not a method' => [fn ($test) => $_ENV['PORTCULLIS_2FA_METHODS'] = 'totp'],
    'another page than wp-login.php' => [fn ($test) => $GLOBALS['pagenow'] = 'index.php'],
]);

it('gives the challenge of a new sign-in, and keeps its token in the browser', function (): void {
    [$status, $body] = ($this->ask)(($this->button)());

    expect($status)->toBe(200)
        ->and($body['challenge'])->toBeString()->toMatch('/^[A-Za-z0-9_-]{20,}$/')
        ->and($body['allowCredentials'])->toBe([])
        ->and($body['userVerification'])->toBe('required')
        ->and($this->token->cookie)->toMatch('/^[0-9a-f]{64}$/')
        ->and(count($this->anonymous->values))->toBe(1)
        ->and($this->step->stopped)->toBeTrue();
});

it('gives nothing to a request that is not the script of the login screen', function (Closure $change): void {
    $change($this);
    [$status, $body] = ($this->ask)(($this->button)());

    expect($status)->toBe(403)
        ->and($body)->toBe([])
        ->and($this->token->cookie)->toBeNull()
        ->and(count($this->anonymous->values))->toBe(0);
})->with([
    'a plain visit' => [fn ($test) => $_SERVER['REQUEST_METHOD'] = 'GET'],
    'without the header' => [function ($test): void {
        unset($_SERVER['HTTP_X_PORTCULLIS']);
    }],
    'the site does not allow it' => [fn ($test) => $test->setting->on = false],
]);

it('stops giving challenges to an address that asks too often', function (): void {
    $button = ($this->button)();

    foreach (range(1, LimitPasskeyChallenges::MAXIMUM) as $ignored) {
        ($this->ask)($button);
    }

    [$status, $body] = ($this->ask)($button);

    expect($status)->toBe(429)
        ->and($body)->toBe([])
        ->and(count($this->anonymous->values))->toBe(LimitPasskeyChallenges::MAXIMUM);
});

it('gives no challenge when requests cannot be counted', function (): void {
    $log = tempnam(sys_get_temp_dir(), 'portcullis');
    $previous = ini_set('error_log', $log);

    try {
        [$status] = ($this->ask)(($this->button)(new ExplodingAttemptStore));
    } finally {
        ini_set('error_log', (string) $previous);
    }

    expect($status)->toBe(503)
        ->and(count($this->anonymous->values))->toBe(0)
        ->and((string) file_get_contents($log))->toContain('passkey challenge not given');
});
