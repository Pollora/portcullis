<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentPasswordlessSetting;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

afterEach(function (): void {
    unset($_ENV['PORTCULLIS_PASSWORDLESS'], $_SERVER['PORTCULLIS_PASSWORDLESS']);
    putenv('PORTCULLIS_PASSWORDLESS');
});

it('is off unless it is asked for', function (): void {
    expect((new EnvironmentPasswordlessSetting)->enabled())->toBeFalse();
});

it('reads the switch from the environment', function (string $value, bool $enabled): void {
    $_ENV['PORTCULLIS_PASSWORDLESS'] = $value;

    expect((new EnvironmentPasswordlessSetting)->enabled())->toBe($enabled);
})->with([
    ['true', true], ['1', true], ['on', true], ['yes', true],
    ['false', false], ['0', false], ['off', false], ['', false], ['maybe', false],
]);

it('reads the switch from the server variables, then from the process', function (): void {
    $_SERVER['PORTCULLIS_PASSWORDLESS'] = 'true';

    expect((new EnvironmentPasswordlessSetting)->enabled())->toBeTrue();

    unset($_SERVER['PORTCULLIS_PASSWORDLESS']);
    putenv('PORTCULLIS_PASSWORDLESS=true');

    expect((new EnvironmentPasswordlessSetting)->enabled())->toBeTrue();
});
