<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\PasswordlessHealth;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Application\Service\PasswordlessFromPolicy;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Domain\Exception\InvalidThrottlePolicyException;
use Pollora\Portcullis\Domain\Model\IpRange;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Domain\Model\ThrottlePolicy;
use Pollora\Portcullis\Domain\Model\ThrottleSettings;
use Pollora\Portcullis\Port\Out\ThrottleSettingsPort;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;
use Pollora\Portcullis\Tests\Support\FixedPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;
use Pollora\Portcullis\Tests\Support\Wp;

afterEach(function (): void {
    unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP']);
});

/**
 * @param  array<string, mixed>  $section
 * @param  list<string>  $proxies
 */
function healthOf(array $section, array $proxies = [], bool $broken = false, bool $library = true): PasswordlessHealth
{
    $policy = new ResolveTwoFactorPolicy([new class($section) implements TwoFactorSettingsLayerPort
    {
        /**
         * @param  array<string, mixed>  $values
         */
        public function __construct(private readonly array $values) {}

        public function source(): SettingSource
        {
            return SettingSource::File;
        }

        /**
         * @return array<string, mixed>
         */
        public function section(): array
        {
            return $this->values;
        }
    }]);
    $throttle = new class($proxies, $broken) implements ThrottleSettingsPort
    {
        /**
         * @param  list<string>  $proxies
         */
        public function __construct(private readonly array $proxies, private readonly bool $broken) {}

        public function isEnabled(): bool
        {
            return true;
        }

        public function settings(): ThrottleSettings
        {
            if ($this->broken) {
                throw InvalidThrottlePolicyException::notAnInteger('X', 'y');
            }

            return new ThrottleSettings(ThrottlePolicy::defaults(), IpRange::listFromString(implode(',', $this->proxies)), [], str_repeat('s', 32), true);
        }
    };

    return new PasswordlessHealth(
        new PasswordlessFromPolicy($policy),
        new ReviewPasswordless($policy, new ScriptedPasskeyVerifier(available: $library), new FixedPasskeyRelyingParty(PasskeyRelyingParty::at('https://example.com/wp-login.php'))),
        $throttle,
        new WordPressHookRegistrar,
    );
}

it('adds its test to Site Health, and leaves anything else alone', function (): void {
    $health = healthOf([]);

    expect($health->add(['direct' => []])['direct']['portcullis_passwordless']['label'])->toBe('Signing in with a passkey alone');

    expect($health->add(['direct' => ['other' => ['label' => 'x', 'test' => 'y']]]))->toHaveKeys(['direct'])
        ->and($health->add(['direct' => []])['direct']['portcullis_passwordless']['test'])->toBe([$health, 'result'])
        ->and($health->add('not an array'))->toBe('not an array')
        ->and($health->add(['direct' => 'oops']))->toBe(['direct' => 'oops'])
        ->and($health->add([]))->toHaveKey('direct.portcullis_passwordless');
});

it('hooks itself on the Site Health tests', function (): void {
    healthOf([])->register();

    $tests = (new WordPressHookRegistrar)->applyFilters('site_status_tests', ['direct' => []]);

    expect($tests)->toHaveKey('direct.portcullis_passwordless');
});

it('is silent while it is off, when something fixes the setting', function (): void {
    $result = healthOf(['enabled' => true, 'passwordless' => false])->result();

    expect($result['status'])->toBe('good')
        ->and($result['label'])->toBe('Signing in with a passkey alone is off')
        ->and($result['actions'])->toBe('');
});

it('is silent while it is off and could not work', function (array $section, bool $library): void {
    expect(healthOf($section, library: $library)->result()['status'])->toBe('good');
})->with([
    'second factor off' => [['enabled' => false], true],
    'passkeys not allowed' => [['enabled' => true, 'methods' => ['email']], true],
    'library missing' => [['enabled' => true], false],
]);

it('suggests turning it on when it is off, open to the administration and able to work', function (): void {
    $result = healthOf(['enabled' => true])->result();

    expect($result['status'])->toBe('recommended')
        ->and($result['label'])->toBe('Signing in with a passkey alone is available')
        ->and($result['actions'])->toBe('<p><a href="'.esc_url(admin_url('options-general.php?page=portcullis')).'">Open the setting</a></p>')
        ->and($result['description'])->toBe('<p>Passkeys are allowed here, and people who have one could sign in with it alone, without a password or a code. It is off: passwords and second factors work as before. Turn it on if you want it; nobody is asked for anything else.</p>')
        ->and($result['test'])->toBe('portcullis_passwordless')
        ->and($result['badge'])->toBe(['label' => 'Security', 'color' => 'blue']);
});

it('sends a network to the settings of the network', function (): void {
    Wp::$multisite = true;

    expect(PasswordlessHealth::settingsUrl())->toBe(network_admin_url('settings.php?page=portcullis'))
        ->and(healthOf(['enabled' => true])->result()['actions'])->toContain(esc_url(network_admin_url('settings.php?page=portcullis')));

    Wp::$multisite = false;

    expect(PasswordlessHealth::settingsUrl())->toBe(admin_url('options-general.php?page=portcullis'));
});

it('says exactly what it says while it is off and fixed by whoever deploys the site', function (): void {
    $result = healthOf(['enabled' => true, 'passwordless' => false])->result();

    expect($result)->toBe([
        'label' => 'Signing in with a passkey alone is off',
        'status' => 'good',
        'badge' => ['label' => 'Security', 'color' => 'blue'],
        'description' => '<p>Nobody is offered it: passwords and second factors work as before.</p>',
        'actions' => '',
        'test' => 'portcullis_passwordless',
    ]);
});

it('is good once on and able to work', function (): void {
    $result = healthOf(['enabled' => true, 'passwordless' => true])->result();

    expect($result['status'])->toBe('good')
        ->and($result['label'])->toBe('Signing in with a passkey alone is on')
        ->and($result['description'])->toBe('<p>The login screen offers it, and a passkey signs in without a password or a code.</p>');
});

it('recommends fixing what keeps it from working', function (): void {
    $result = healthOf(['enabled' => false, 'passwordless' => true])->result();

    expect($result['status'])->toBe('recommended')
        ->and($result['label'])->toBe('Signing in with a passkey alone needs attention')
        ->and($result['description'])->toStartWith('<p>')->toEndWith('</p>')->toContain('needs the second factor to be on');
});

it('puts each problem in a paragraph of its own', function (): void {
    $description = healthOf(['enabled' => true, 'passwordless' => true], library: false)->result()['description'];
    assert(is_string($description));

    expect($description)->toStartWith('<p>')->toEndWith('</p>')->and(str_contains($description, '</p><p>'))->toBeFalse();

    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.7';
    $both = healthOf(['enabled' => true, 'passwordless' => true], library: false)->result()['description'];
    assert(is_string($both));

    expect(substr_count($both, '<p>'))->toBe(2)->and($both)->toContain('</p><p>');
});

it('names each problem', function (array $section, bool $library, string $sentence): void {
    expect(healthOf($section + ['passwordless' => true], library: $library)->result()['description'])->toContain($sentence);
})->with([
    'second factor off' => [['enabled' => false], true, 'needs the second factor to be on'],
    'passkeys not allowed' => [['enabled' => true, 'methods' => ['email']], true, 'passkeys are not allowed'],
    'library missing' => [['enabled' => true], false, 'the WebAuthn library is installed'],
]);

it('says when browsers cannot be offered passkeys here', function (): void {
    $policy = new ResolveTwoFactorPolicy([new class implements TwoFactorSettingsLayerPort
    {
        public function source(): SettingSource
        {
            return SettingSource::File;
        }

        /**
         * @return array<string, bool>
         */
        public function section(): array
        {
            return ['enabled' => true, 'passwordless' => true];
        }
    }]);
    $health = new PasswordlessHealth(new PasswordlessFromPolicy($policy), new ReviewPasswordless($policy, new ScriptedPasskeyVerifier, new FixedPasskeyRelyingParty(null)), healthThrottle(), new WordPressHookRegistrar);

    expect($health->result()['description'])->toContain('HTTPS under a domain name');
});

function healthThrottle(): ThrottleSettingsPort
{
    return new class implements ThrottleSettingsPort
    {
        public function isEnabled(): bool
        {
            return true;
        }

        public function settings(): ThrottleSettings
        {
            return new ThrottleSettings(ThrottlePolicy::defaults(), [], [], str_repeat('s', 32), true);
        }
    };
}

it('warns of a reverse proxy nobody listed', function (string $header): void {
    $_SERVER[$header] = '203.0.113.9';

    $result = healthOf(['enabled' => true, 'passwordless' => true])->result();

    expect($result['status'])->toBe('recommended')
        ->and($result['description'])->toContain('PORTCULLIS_TRUSTED_PROXIES');
})->with(['HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP']);

it('does not warn once the proxy is listed, or when nothing is relayed', function (): void {
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

    expect(healthOf(['enabled' => true, 'passwordless' => true], ['10.0.0.0/8'])->result()['status'])->toBe('good');

    unset($_SERVER['HTTP_X_FORWARDED_FOR']);
    $_SERVER['HTTP_CF_CONNECTING_IP'] = '';

    expect(healthOf(['enabled' => true, 'passwordless' => true])->result()['status'])->toBe('good');
});

it('cannot tell about proxies when the settings cannot be read, and says nothing of them', function (): void {
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

    expect(healthOf(['enabled' => true, 'passwordless' => true], broken: true)->result()['description'])->toContain('PORTCULLIS_TRUSTED_PROXIES');
});
