<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WebAuthn\LibraryPasskeyVerifier;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyCeremony;
use Pollora\Portcullis\Tests\Support\SoftwareAuthenticator;

beforeEach(function (): void {
    $this->verifier = new LibraryPasskeyVerifier;
    $this->authenticator = new SoftwareAuthenticator;
    $this->handle = random_bytes(32);
    $this->ceremony = new PasskeyCeremony(random_bytes(32), 'example.com', ['https://example.com']);
});

it('is available when the library is installed', function (): void {
    expect($this->verifier->isAvailable())->toBeTrue();
});

it('registers the key an authenticator created for this ceremony', function (): void {
    $key = $this->verifier->register($this->authenticator->create($this->ceremony->challenge, 'example.com'), $this->ceremony, $this->handle);

    expect($key)->toBeInstanceOf(Passkey::class)
        ->and($key?->id)->toBe($this->authenticator->id)
        ->and($key?->rpId)->toBe('example.com')
        ->and($key?->counter)->toBe(0)
        ->and($key?->transports)->toBe(['internal'])
        ->and($key?->aaguid)->toBe('00000000-0000-0000-0000-000000000000');
});

it('reads answers in the full shape browsers post', function (): void {
    $this->authenticator->likeBrowsers = true;
    $key = $this->verifier->register($this->authenticator->create($this->ceremony->challenge, 'example.com'), $this->ceremony, $this->handle);
    $signIn = new PasskeyCeremony(random_bytes(32), 'example.com', ['https://example.com']);

    expect($key?->id)->toBe($this->authenticator->id)
        ->and($key instanceof Passkey ? $this->verifier->verify($this->authenticator->get($signIn->challenge, 'example.com', $this->handle), $signIn, $key, $this->handle) : null)->toBe(1);
});

it('refuses a key made for another challenge, domain or origin, or without verifying the person', function (Closure $spoil): void {
    [$answer, $ceremony] = $spoil($this->authenticator, $this->ceremony);

    expect($this->verifier->register($answer, $ceremony, $this->handle))->toBeNull();
})->with([
    'another challenge' => [fn (SoftwareAuthenticator $a, PasskeyCeremony $c): array => [$a->create(random_bytes(32), 'example.com'), $c]],
    'another domain' => [fn (SoftwareAuthenticator $a, PasskeyCeremony $c): array => [$a->create($c->challenge, 'evil.example'), $c]],
    'another origin' => [function (SoftwareAuthenticator $a, PasskeyCeremony $c): array {
        $a->origin = 'https://evil.example';

        return [$a->create($c->challenge, 'example.com'), $c];
    }],
    'the person not verified' => [function (SoftwareAuthenticator $a, PasskeyCeremony $c): array {
        $a->verifies = false;

        return [$a->create($c->challenge, 'example.com'), $c];
    }],
    'an assertion' => [fn (SoftwareAuthenticator $a, PasskeyCeremony $c): array => [$a->get($c->challenge, 'example.com', 'x'), $c]],
    'not JSON' => [fn (SoftwareAuthenticator $a, PasskeyCeremony $c): array => ['{', $c]],
]);

it('verifies a signature of the registered key, and gives its counter', function (): void {
    $key = $this->verifier->register($this->authenticator->create($this->ceremony->challenge, 'example.com'), $this->ceremony, $this->handle);
    $login = new PasskeyCeremony(random_bytes(32), 'example.com', ['https://example.com']);

    expect($key)->not->toBeNull()
        ->and($this->verifier->verify($this->authenticator->get($login->challenge, 'example.com', $this->handle), $login, $key ?? throw new LogicException, $this->handle))->toBe(1);
});

it('takes a key whose coordinates start with a zero byte', function (): void {
    // About one key in 64 has one; draw until one comes, so the case never depends on luck.
    do {
        $authenticator = new SoftwareAuthenticator;
    } while ($authenticator->shortestCoordinate() === 32);

    $key = $this->verifier->register($authenticator->create($this->ceremony->challenge, 'example.com'), $this->ceremony, $this->handle);
    $login = new PasskeyCeremony(random_bytes(32), 'example.com', ['https://example.com']);

    expect($key)->not->toBeNull()
        ->and($this->verifier->verify($authenticator->get($login->challenge, 'example.com', $this->handle), $login, $key ?? throw new LogicException, $this->handle))->toBe(1);
});

it('refuses an assertion that does not prove the account', function (Closure $spoil): void {
    $key = $this->verifier->register($this->authenticator->create($this->ceremony->challenge, 'example.com'), $this->ceremony, $this->handle) ?? throw new LogicException;
    $login = new PasskeyCeremony(random_bytes(32), 'example.com', ['https://example.com']);

    [$answer, $key, $handle] = $spoil($this->authenticator, $login, $key, $this->handle);

    expect($this->verifier->verify($answer, $login, $key, $handle))->toBeNull();
})->with([
    'another challenge' => [fn ($a, $c, $k, $h): array => [$a->get(random_bytes(32), 'example.com', $h), $k, $h]],
    'another domain' => [fn ($a, $c, $k, $h): array => [$a->get($c->challenge, 'evil.example', $h), $k, $h]],
    'the person not verified' => [function ($a, $c, $k, $h): array {
        $a->verifies = false;

        return [$a->get($c->challenge, 'example.com', $h), $k, $h];
    }],
    'another key' => [fn ($a, $c, $k, $h): array => [(new SoftwareAuthenticator)->get($c->challenge, 'example.com', $h), $k, $h]],
    'a key signed by another one' => [fn ($a, $c, $k, $h): array => [(new SoftwareAuthenticator)->get($c->challenge, 'example.com', $h), new Passkey($k->id, (new SoftwareAuthenticator)->id, 0, 'example.com', '', 0), $h]],
    'a counter already seen' => [fn ($a, $c, $k, $h): array => [$a->get($c->challenge, 'example.com', $h), new Passkey($k->id, $k->publicKey, 5, 'example.com', '', 0), $h]],
    'another account' => [fn ($a, $c, $k, $h): array => [$a->get($c->challenge, 'example.com', $h), $k, random_bytes(32)]],
    'a registration' => [fn ($a, $c, $k, $h): array => [$a->create($c->challenge, 'example.com'), $k, $h]],
    'not JSON' => [fn ($a, $c, $k, $h): array => ['nope', $k, $h]],
]);
