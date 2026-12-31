<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\CookieLoginStep;
use Pollora\Portcullis\Tests\Support\Cookies;
use Pollora\Portcullis\Tests\Support\Login;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

require_once __DIR__.'/../../Support/cookie-fakes.php';

beforeEach(function (): void {
    Cookies::$sent = [];
    $this->step = new CookieLoginStep;
});

afterEach(function (): void {
    $_COOKIE = [];
});

it('keeps the token where no script and no other site can use it', function (bool $secure): void {
    Login::$ssl = $secure;

    $this->step->giveToken('token', 1234);

    expect(Cookies::$sent)->toBe([[($secure ? '__Host-' : '').'portcullis_pending', 'token', [
        'expires' => 1234, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict',
    ]]]);
})->with(['https' => [true], 'http' => [false]]);

it('takes the token back with an empty cookie that already expired', function (): void {
    Login::$ssl = false;
    $this->step->takeTokenBack();

    expect(Cookies::$sent[0][0])->toBe('portcullis_pending')
        ->and(Cookies::$sent[0][1])->toBe('')
        ->and(Cookies::$sent[0][2]['expires'])->toBe(1);
});

it('gives each account its own trusted browser cookie, and reads it back', function (): void {
    Login::$ssl = false;
    $this->step->giveTrustedToken(7, 'first', 1000);
    $this->step->giveTrustedToken(8, 'second', 1000);

    [$seven, $eight] = array_column(Cookies::$sent, 0);
    $_COOKIE[$seven] = str_repeat('a', 64);

    expect($seven)->toBe('portcullis_trusted_'.substr(hash('sha256', 'portcullis-trusted|7'), 0, 16))
        ->and($eight)->not->toBe($seven)
        ->and($this->step->trustedToken(7))->toBe(str_repeat('a', 64))
        ->and($this->step->trustedToken(8))->toBeNull();
});

it('puts the host prefix on every cookie over HTTPS, and reads them back under it only', function (): void {
    Login::$ssl = true;
    $trusted = 'portcullis_trusted_'.substr(hash('sha256', 'portcullis-trusted|7'), 0, 16);

    $this->step->giveToken('token', 1234);
    $this->step->takeTokenBack();
    $this->step->giveTrustedToken(7, 'trusted', 1234);
    $_COOKIE['portcullis_pending'] = str_repeat('a', 64);
    $_COOKIE[$trusted] = str_repeat('b', 64);

    expect(array_column(Cookies::$sent, 0))->toBe(['__Host-portcullis_pending', '__Host-portcullis_pending', '__Host-'.$trusted])
        ->and($this->step->token())->toBeNull()
        ->and($this->step->trustedToken(7))->toBeNull();

    $_COOKIE['__Host-portcullis_pending'] = str_repeat('a', 64);
    $_COOKIE['__Host-'.$trusted] = str_repeat('b', 64);

    expect($this->step->token())->toBe(str_repeat('a', 64))
        ->and($this->step->trustedToken(7))->toBe(str_repeat('b', 64));
});

it('ignores a cookie that is not a token', function (mixed $value): void {
    Login::$ssl = false;
    $_COOKIE['portcullis_pending'] = $value;

    expect($this->step->token())->toBeNull();
})->with(['short' => ['abc'], 'a list' => [['x']], 'with a line break' => [str_repeat('a', 64)."\n"], 'too long' => [str_repeat('a', 65)]]);
