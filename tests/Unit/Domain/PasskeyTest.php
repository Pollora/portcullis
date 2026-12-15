<?php

declare(strict_types=1);

use Pollora\Portcullis\Domain\Model\Passkey;

it('accepts a counter that goes up, or stays at zero for keys that keep none', function (int $kept, int $reported, bool $accepted): void {
    expect((new Passkey('id', 'key', $kept, 'example.com', 'Key', 1))->accepts($reported))->toBe($accepted);
})->with([
    'no counter' => [0, 0, true],
    'first count' => [0, 1, true],
    'going up' => [5, 6, true],
    'the same again' => [5, 5, false],
    'going back' => [5, 4, false],
    'back to zero' => [5, 0, false],
]);

it('records a use without changing the rest', function (): void {
    $key = new Passkey('id', 'key', 1, 'example.com', 'Key', 10, null, ['usb'], 'model');

    expect($key->usedAt(2, 99))->toEqual(new Passkey('id', 'key', 2, 'example.com', 'Key', 10, 99, ['usb'], 'model'));
});

it('names a key on one bounded line, or after the default', function (string $typed, string $name): void {
    expect(Passkey::nameFrom($typed, 'Passkey'))->toBe($name);
})->with([
    'as typed' => ['  My phone ', 'My phone'],
    'on one line' => ["Work\n\tlaptop", 'Work laptop'],
    'nothing' => [" \n ", 'Passkey'],
    'too long' => [str_repeat('é', 70), str_repeat('é', 64)],
]);

it('writes binary values in base64url and reads them back', function (): void {
    $bytes = "\xfb\xff\x00a";

    expect(Passkey::encode($bytes))->toBe('-_8AYQ')
        ->and(Passkey::decode('-_8AYQ'))->toBe($bytes)
        ->and(Passkey::decode(''))->toBe('');
});

it('reads nothing from what is not base64url', function (string $encoded): void {
    expect(Passkey::decode($encoded))->toBeNull();
})->with(['padding' => ['YQ=='], 'standard alphabet' => ['+/8A'], 'one character too many' => ['YWJjZ'], 'a line break' => ["YQ\n"]]);

it('keeps what it was told about being discoverable when it proves the account', function (?bool $discoverable): void {
    $key = new Passkey('id', 'key', 1, 'example.com', 'Key', 10, null, [], '', $discoverable);

    expect($key->usedAt(2, 99)->discoverable)->toBe($discoverable);
})->with([[true], [false], [null]]);

it('may open an account alone unless its authenticator said it cannot', function (?bool $discoverable, bool $alone): void {
    expect((new Passkey('id', 'key', 0, 'example.com', 'Key', 1, null, [], '', $discoverable))->mayOpenAlone())->toBe($alone);
})->with([
    'kept by the authenticator' => [true, true],
    'never told' => [null, true],
    'not kept' => [false, false],
]);
