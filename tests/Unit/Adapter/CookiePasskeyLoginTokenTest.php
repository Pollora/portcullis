<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\CookiePasskeyLoginToken;
use Pollora\Portcullis\Tests\Support\Cookies;
use Pollora\Portcullis\Tests\Support\Login;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

require_once __DIR__.'/../../Support/cookie-fakes.php';

beforeEach(function (): void {
    Login::$ssl = false;
    Cookies::$sent = [];
    $this->cookie = new CookiePasskeyLoginToken;
});

afterEach(function (): void {
    $_COOKIE = [];
});

it('keeps the token where no script and no other site can use it', function (bool $secure): void {
    Login::$ssl = $secure;

    $this->cookie->give('token', 1234);

    expect(Cookies::$sent)->toBe([[($secure ? '__Host-' : '').'portcullis_passkey_login', 'token', [
        'expires' => 1234, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict',
    ]]]);
})->with(['https' => [true], 'http' => [false]]);

it('forgets the token with an empty cookie that already expired', function (): void {
    $this->cookie->forget();

    expect(Cookies::$sent[0][0])->toBe('portcullis_passkey_login')
        ->and(Cookies::$sent[0][1])->toBe('')
        ->and(Cookies::$sent[0][2]['expires'])->toBe(1);
});

it('reads the token the browser sends back, if it is one', function (mixed $sent, ?string $token): void {
    $_COOKIE['portcullis_passkey_login'] = $sent;
    Login::$ssl = false;

    expect($this->cookie->token())->toBe($token);
})->with([
    'a token' => [str_repeat('a1', 32), str_repeat('a1', 32)],
    'too short' => [str_repeat('a', 63), null],
    'too long' => [str_repeat('a', 65), null],
    'not hexadecimal' => [str_repeat('g', 64), null],
    'with a line break' => [str_repeat('a', 64)."\n", null],
    'not text' => [['a'], null],
]);

it('over HTTPS, reads and gives only the cookie only this host can set', function (): void {
    Login::$ssl = true;
    $_COOKIE['portcullis_passkey_login'] = str_repeat('a', 64);

    expect($this->cookie->token())->toBeNull();

    $_COOKIE['__Host-portcullis_passkey_login'] = str_repeat('b', 64);

    expect($this->cookie->token())->toBe(str_repeat('b', 64));

    Login::$ssl = false;
});

it('reads nothing when the browser sends nothing', function (): void {
    unset($_COOKIE['portcullis_passkey_login']);

    expect($this->cookie->token())->toBeNull();
});
