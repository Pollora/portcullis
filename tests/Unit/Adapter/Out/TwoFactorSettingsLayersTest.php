<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\StoredTwoFactorSettings;
use Pollora\Portcullis\Domain\Model\SettingSource;

afterEach(function (): void {
    unset($_ENV['PORTCULLIS_2FA'], $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'], $_ENV['PORTCULLIS_2FA_GRACE_DAYS'], $_ENV['PORTCULLIS_2FA_METHODS'], $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'], $_ENV['PORTCULLIS_PASSWORDLESS']);
});

it('reads the environment as written, nothing when unset', function (): void {
    $layer = new EnvironmentTwoFactorSettings;

    expect($layer->source())->toBe(SettingSource::Environment)
        ->and($layer->section())->toBe(['enabled' => null, 'require_roles' => null, 'grace_days' => null, 'methods' => null, 'trusted_devices_days' => null, 'passwordless' => null]);

    $_ENV['PORTCULLIS_2FA'] = 'true';
    $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = 'administrator';
    $_ENV['PORTCULLIS_2FA_GRACE_DAYS'] = '3';
    $_ENV['PORTCULLIS_2FA_METHODS'] = 'email';
    $_ENV['PORTCULLIS_2FA_TRUSTED_DAYS'] = '30';
    $_ENV['PORTCULLIS_PASSWORDLESS'] = 'true';

    expect($layer->section())->toBe(['enabled' => 'true', 'require_roles' => 'administrator', 'grace_days' => '3', 'methods' => 'email', 'trusted_devices_days' => '30', 'passwordless' => 'true']);
});

it('reads the two_factor section of the configuration file', function (): void {
    $layer = new FileTwoFactorSettings(static fn (): array => ['two_factor' => ['enabled' => true]]);

    expect($layer->source())->toBe(SettingSource::File)
        ->and($layer->section())->toBe(['enabled' => true])
        ->and((new FileTwoFactorSettings(static fn (): array => []))->section())->toBeNull()
        ->and((new FileTwoFactorSettings(static fn (): null => null))->section())->toBeNull()
        ->and((new FileTwoFactorSettings(static fn (): string => 'oops'))->section())->toBe('oops');
});

it('has no file outside an application and without the constant', function (): void {
    expect((new FileTwoFactorSettings)->section())->toBeNull();
});

it('reads the PORTCULLIS_CONFIG constant', function (): void {
    $code = <<<'PHP'
    define('PORTCULLIS_CONFIG', ['two_factor' => ['grace_days' => 4]]);
    echo json_encode((new Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings)->section());
    PHP;

    expect(runInSubprocess($code)['stdout'])->toBe('{"grace_days":4}');
});

it('reads the application configuration under pollora.portcullis', function (): void {
    $code = <<<'PHP'
    echo json_encode((new Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings)->section());
    PHP;

    $config = "function config(string \$key): array { return ['two_factor' => ['key' => \$key]]; }";

    expect(runInSubprocess($code, prelude: $config)['stdout'])->toBe('{"key":"pollora.portcullis"}');
});

it('survives a config() with no application behind it', function (): void {
    $code = <<<'PHP'
    var_export((new Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings)->section());
    PHP;

    $config = "function config(string \$key): mixed { throw new RuntimeException('no application'); }";

    expect(runInSubprocess($code, prelude: $config)['stdout'])->toBe('NULL');
});

it('reads what was saved in the database, nothing when nothing was', function (): void {
    $layer = new StoredTwoFactorSettings;

    expect($layer->source())->toBe(SettingSource::Database)->and($layer->section())->toBeNull();

    update_option('portcullis_two_factor', ['enabled' => true]);

    expect($layer->section())->toBe(['enabled' => true]);

    update_option('portcullis_two_factor', false);

    expect($layer->section())->toBeNull();
});
