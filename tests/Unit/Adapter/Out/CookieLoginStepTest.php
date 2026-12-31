<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\CookieLoginStep;
use Pollora\Portcullis\Tests\Support\Login;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

afterEach(function (): void {
    $_COOKIE = [];
});

it('reads back a token of its own shape only', function (mixed $cookie, ?string $expected): void {
    Login::$ssl = false;
    $_COOKIE = ['portcullis_pending' => $cookie];

    expect((new CookieLoginStep)->token())->toBe($expected);
})->with([
    [str_repeat('a', 64), str_repeat('a', 64)],
    [str_repeat('a', 63), null],
    [str_repeat('a', 64)."\n", null],
    [['array'], null],
    [null, null],
]);

it('gives a token and takes it back without failing', function (): void {
    // The attributes of a cookie are not observable from the command line: the
    // integration pass reads them on a real response.
    set_error_handler(static fn (): bool => true);

    $step = new CookieLoginStep;
    $step->giveToken(str_repeat('a', 64), 2_000_000_000);
    $step->takeTokenBack();

    restore_error_handler();

    expect($_COOKIE)->toBe([]);
});
