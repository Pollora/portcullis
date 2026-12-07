<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorPolicy;

afterEach(function (): void {
    unset($_ENV['PORTCULLIS_2FA'], $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'], $_ENV['PORTCULLIS_2FA_GRACE_DAYS']);
});

it('is off and requires nothing by default', function (): void {
    $policy = (new EnvironmentTwoFactorPolicy)->policy();

    expect($policy->enabled)->toBeFalse()->and($policy->requiredRoles)->toBe([])->and($policy->graceDays)->toBe(14);
});

it('reads the roles and the grace', function (): void {
    $_ENV['PORTCULLIS_2FA'] = 'true';
    $_ENV['PORTCULLIS_2FA_REQUIRE_ROLES'] = ' administrator, ,editor,';
    $_ENV['PORTCULLIS_2FA_GRACE_DAYS'] = '-1';

    $policy = (new EnvironmentTwoFactorPolicy)->policy();

    expect($policy->enabled)->toBeTrue()->and($policy->requiredRoles)->toBe(['administrator', 'editor'])->and($policy->graceDays)->toBe(0);
});

it('keeps the default grace over a value that is no number', function (): void {
    $log = (string) tempnam(sys_get_temp_dir(), 'portcullis');
    ini_set('error_log', $log);
    $_ENV['PORTCULLIS_2FA_GRACE_DAYS'] = 'soon';

    expect((new EnvironmentTwoFactorPolicy)->policy()->graceDays)->toBe(14)
        ->and((string) file_get_contents($log))->toContain('PORTCULLIS_2FA_GRACE_DAYS');

    unlink($log);
});
