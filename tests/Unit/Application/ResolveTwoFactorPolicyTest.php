<?php

declare(strict_types=1);

use Pollora\Portcullis\Application\Service\PasswordlessFromPolicy;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Domain\Model\IgnoredSetting;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;

function layer(SettingSource $source, mixed $section): TwoFactorSettingsLayerPort
{
    return new class($source, $section) implements TwoFactorSettingsLayerPort
    {
        public function __construct(private readonly SettingSource $source, private readonly mixed $section) {}

        public function source(): SettingSource
        {
            return $this->source;
        }

        public function section(): mixed
        {
            return $this->section;
        }
    };
}

it('is off, requires nothing and says everything is the default', function (): void {
    $resolved = (new ResolveTwoFactorPolicy([layer(SettingSource::File, null)]))->resolve();

    expect($resolved->policy->enabled)->toBeFalse()
        ->and($resolved->policy->requiredRoles)->toBe([])
        ->and($resolved->policy->graceDays)->toBe(14)
        ->and([$resolved->enabled, $resolved->requiredRoles, $resolved->graceDays])->toBe(array_fill(0, 3, SettingSource::Default))
        ->and($resolved->policy->emailCode)->toBeFalse()
        ->and($resolved->ignored)->toBe([]);
});

it('resolves each setting on its own, the first layer holding it winning', function (): void {
    $resolved = (new ResolveTwoFactorPolicy([
        layer(SettingSource::Environment, ['enabled' => null, 'require_roles' => null, 'grace_days' => '3']),
        layer(SettingSource::File, ['require_roles' => ['editor'], 'grace_days' => 5]),
        layer(SettingSource::Database, ['enabled' => true, 'require_roles' => ['author'], 'grace_days' => 7]),
    ]))->resolve();

    expect($resolved->policy->enabled)->toBeTrue()
        ->and($resolved->policy->requiredRoles)->toBe(['editor'])
        ->and($resolved->policy->graceDays)->toBe(3)
        ->and($resolved->enabled)->toBe(SettingSource::Database)
        ->and($resolved->requiredRoles)->toBe(SettingSource::File)
        ->and($resolved->graceDays)->toBe(SettingSource::Environment)
        ->and($resolved->ignored)->toBe([]);
});

it('lets the environment turn it off against the file and the database', function (mixed $off): void {
    $policy = new ResolveTwoFactorPolicy([
        layer(SettingSource::Environment, ['enabled' => $off]),
        layer(SettingSource::File, ['enabled' => true]),
        layer(SettingSource::Database, ['enabled' => true]),
    ]);

    expect($policy->policy()->enabled)->toBeFalse()->and($policy->resolve()->enabled)->toBe(SettingSource::Environment);
})->with([[false], ['false'], ['0'], [0], [' OFF '], ['no'], ['disabled']]);

it('reads the ways of saying yes', function (mixed $on): void {
    expect((new ResolveTwoFactorPolicy([layer(SettingSource::File, ['enabled' => $on])]))->policy()->enabled)->toBeTrue();
})->with([[true], ['TRUE'], ['1'], [1], ['on'], [' yes '], ['enabled']]);

it('reads roles written with commas, and a negative grace as none', function (): void {
    $policy = (new ResolveTwoFactorPolicy([
        layer(SettingSource::Environment, ['require_roles' => ' administrator, ,editor,', 'grace_days' => ' -1 ']),
    ]))->policy();

    expect($policy->requiredRoles)->toBe(['administrator', 'editor'])->and($policy->graceDays)->toBe(0);
});

it('lets a stronger layer require no role at all', function (): void {
    $resolved = (new ResolveTwoFactorPolicy([
        layer(SettingSource::File, ['require_roles' => []]),
        layer(SettingSource::Database, ['require_roles' => ['administrator']]),
    ]))->resolve();

    expect($resolved->policy->requiredRoles)->toBe([])->and($resolved->requiredRoles)->toBe(SettingSource::File);
});

it('reports what it cannot use and falls back to the next layer', function (string $key, mixed $unusable): void {
    $resolved = (new ResolveTwoFactorPolicy([
        layer(SettingSource::File, [$key => $unusable]),
        layer(SettingSource::Database, ['enabled' => true, 'require_roles' => ['administrator'], 'grace_days' => 2]),
    ]))->resolve();

    expect($resolved->policy->enabled)->toBeTrue()
        ->and($resolved->policy->requiredRoles)->toBe(['administrator'])
        ->and($resolved->policy->graceDays)->toBe(2)
        ->and($resolved->ignored)->toEqual([new IgnoredSetting(SettingSource::File, $key)])
        ->and($resolved->ignored[0]->message())->toBe(sprintf('The two-factor setting "%s" from the file is ignored: unknown name or unusable value.', $key));
})->with([
    ['enabled', 'maybe'],
    ['enabled', []],
    ['require_roles', 12],
    ['require_roles', ['editor', 12]],
    ['grace_days', 'soon'],
    ['grace_days', '2 days'],
    ['grace_days', 1.5],
    ['require_role', ['administrator']],
]);

it('reports a section that is not an array', function (): void {
    $resolved = (new ResolveTwoFactorPolicy([
        layer(SettingSource::File, 'yes'),
        layer(SettingSource::Database, ['enabled' => true]),
    ]))->resolve();

    expect($resolved->policy->enabled)->toBeTrue()
        ->and($resolved->ignored)->toEqual([new IgnoredSetting(SettingSource::File)])
        ->and($resolved->ignored[0]->message())->toBe('The two-factor settings from the file are ignored: an array is expected.');
});

it('locks what the deployment decided, and only that', function (): void {
    expect(array_map(static fn (SettingSource $source): bool => $source->locks(), SettingSource::cases()))
        ->toBe([true, true, false, false]);
});

it('allows codes by email only when a layer lists them', function (mixed $written, bool $allowed, array $offered): void {
    $resolved = (new ResolveTwoFactorPolicy([layer(SettingSource::File, ['methods' => $written])]))->resolve();

    expect($resolved->policy->emailCode)->toBe($allowed)
        ->and($resolved->policy->methods())->toBe($offered)
        ->and($resolved->methods)->toBe($written === null ? SettingSource::Default : SettingSource::File)
        ->and($resolved->ignored)->toBe([]);
})->with([
    'not written, passkeys included' => [null, false, ['totp', 'recovery_codes', 'passkey']],
    'the app alone' => [['totp'], false, ['totp', 'recovery_codes']],
    'nothing, the app stays' => [[], false, ['totp', 'recovery_codes']],
    'a list with email' => [['totp', 'email'], true, ['totp', 'recovery_codes', 'email']],
    'written with commas' => ['totp, recovery_codes, email', true, ['totp', 'recovery_codes', 'email']],
    'passkeys named' => [['passkey', 'sms'], false, ['totp', 'recovery_codes', 'passkey', 'sms']],
]);

it('offers passkeys only where the methods are not named, or name them', function (): void {
    $named = (new ResolveTwoFactorPolicy([layer(SettingSource::File, ['methods' => 'passkey,email'])]))->resolve()->policy;

    expect((new ResolveTwoFactorPolicy([]))->resolve()->policy->passkeys)->toBeTrue()
        ->and($named->passkeys)->toBeTrue()
        ->and($named->addedMethods)->toBe([])
        ->and((new ResolveTwoFactorPolicy([layer(SettingSource::File, ['methods' => 'totp'])]))->resolve()->policy->passkeys)->toBeFalse();
});

it('ignores a list naming a method that does not exist', function (): void {
    $resolved = (new ResolveTwoFactorPolicy([
        layer(SettingSource::Environment, ['methods' => 'email,Sms!']),
        layer(SettingSource::Database, ['methods' => ['totp']]),
    ]))->resolve();

    expect($resolved->policy->emailCode)->toBeFalse()
        ->and($resolved->methods)->toBe(SettingSource::Database)
        ->and($resolved->ignored)->toEqual([new IgnoredSetting(SettingSource::Environment, 'methods')]);
});

it('reads how long a browser can be trusted, never by default', function (mixed $written, int $days, bool $ignored): void {
    $resolved = (new ResolveTwoFactorPolicy([layer(SettingSource::File, ['trusted_devices_days' => $written])]))->resolve();

    expect($resolved->policy->trustedDays)->toBe($days)
        ->and($resolved->trustedDays)->toBe($ignored || $written === null ? SettingSource::Default : SettingSource::File)
        ->and($resolved->ignored)->toHaveCount($ignored ? 1 : 0);
})->with([
    'not written' => [null, 0, false],
    'a month' => ['30', 30, false],
    'the longest' => [90, 90, false],
    'too long' => [91, 0, true],
    'negative' => [-1, 0, false],
    'words' => ['always', 0, true],
]);

it('allows added methods by name, next to the built-in ones, a typo included', function (mixed $written, array $added): void {
    $policy = (new ResolveTwoFactorPolicy([layer(SettingSource::File, ['methods' => $written])]))->policy();

    expect($policy->addedMethods)->toBe($added)
        ->and($policy->methods())->toBe([...($policy->emailCode ? ['totp', 'recovery_codes', 'email'] : ['totp', 'recovery_codes']), ...$added]);
})->with([
    'none' => [['totp'], []],
    'one, twice' => ['sms, sms', ['sms']],
    'after the built-in ones' => [['sms', 'email', 'hardware_key-2'], ['sms', 'hardware_key-2']],
    'a typo' => ['emial', ['emial']],
    'the longest name' => [[str_repeat('a', 32)], [str_repeat('a', 32)]],
]);

it('ignores methods holding something that cannot be a name', function (string $written): void {
    $resolved = (new ResolveTwoFactorPolicy([layer(SettingSource::File, ['methods' => ['sms', $written]])]))->resolve();

    expect($resolved->policy->addedMethods)->toBe([])
        ->and($resolved->ignored)->toEqual([new IgnoredSetting(SettingSource::File, 'methods')]);
})->with([str_repeat('a', 33), 'Sms', 'two words', "sms\n!"]);

it('keeps signing in with a passkey alone off, and from the default, until a layer says otherwise', function (): void {
    $resolved = (new ResolveTwoFactorPolicy([layer(SettingSource::File, ['enabled' => true])]))->resolve();

    expect($resolved->passwordless)->toBeFalse()
        ->and($resolved->passwordlessSource)->toBe(SettingSource::Default)
        ->and((new PasswordlessFromPolicy(new ResolveTwoFactorPolicy([layer(SettingSource::File, null)])))->enabled())->toBeFalse();
});

it('lets the strongest layer decide signing in with a passkey alone, as it does the rest', function (): void {
    $policy = new ResolveTwoFactorPolicy([
        layer(SettingSource::Environment, ['passwordless' => 'off']),
        layer(SettingSource::File, ['passwordless' => true]),
        layer(SettingSource::Database, ['passwordless' => true]),
    ]);
    $resolved = $policy->resolve();

    expect($resolved->passwordless)->toBeFalse()
        ->and($resolved->passwordlessSource)->toBe(SettingSource::Environment)
        ->and((new PasswordlessFromPolicy($policy))->enabled())->toBeFalse();
});

it('reads signing in with a passkey alone from the database when nothing above fixes it', function (): void {
    $policy = new ResolveTwoFactorPolicy([layer(SettingSource::Environment, ['passwordless' => null]), layer(SettingSource::Database, ['passwordless' => true])]);

    expect($policy->resolve()->passwordlessSource)->toBe(SettingSource::Database)
        ->and((new PasswordlessFromPolicy($policy))->enabled())->toBeTrue();
});

it('reports a value of signing in with a passkey alone it cannot understand, and uses the next layer', function (): void {
    $resolved = (new ResolveTwoFactorPolicy([layer(SettingSource::Environment, ['passwordless' => 'perhaps']), layer(SettingSource::File, ['passwordless' => true])]))->resolve();

    expect($resolved->passwordless)->toBeTrue()
        ->and($resolved->ignored)->toEqual([new IgnoredSetting(SettingSource::Environment, 'passwordless')]);
});
