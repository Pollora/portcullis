<?php

declare(strict_types=1);

use Pollora\Portcullis\Domain\Exception\InvalidTotpSecretException;
use Pollora\Portcullis\Domain\Model\Totp;
use Pollora\Portcullis\Domain\Model\TotpSecret;

function rfcSecret(): TotpSecret
{
    return TotpSecret::fromBytes('12345678901234567890');
}

it('computes the codes of RFC 6238', function (int $time, string $code): void {
    expect(Totp::codeAt(rfcSecret(), intdiv($time, 30)))->toBe($code);
})->with([
    [59, '287082'],
    [1111111109, '081804'],
    [1111111111, '050471'],
    [1234567890, '005924'],
    [2000000000, '279037'],
    [20000000000, '353130'],
]);

it('accepts one period of drift on each side, and no more', function (int $offset, bool $accepted): void {
    $step = 37037037;
    $found = Totp::matchingStep(rfcSecret(), Totp::codeAt(rfcSecret(), $step + $offset), $step * 30);

    expect($found)->toBe($accepted ? $step + $offset : null);
})->with([[-2, false], [-1, true], [0, true], [1, true], [2, false]]);

it('refuses a code of a period already used', function (int $lastUsed, ?int $expected): void {
    expect(Totp::matchingStep(rfcSecret(), '081804', 1111111109, $lastUsed))->toBe($expected);
})->with([
    'before it' => [37037035, 37037036],
    'that very one' => [37037036, null],
    'after it' => [37037037, null],
]);

it('ignores the spaces apps display', function (): void {
    expect(Totp::matchingStep(rfcSecret(), '081 804', 1111111109))->toBe(37037036);
});

it('does not take another shape for a code', function (string $value): void {
    expect(Totp::looksLikeCode($value))->toBeFalse()
        ->and(Totp::matchingStep(rfcSecret(), $value, 1111111109))->toBeNull();
})->with(['', '08180', '0818040', '08180a', "081804\n", '-81804']);

it('writes and reads keys in base32', function (): void {
    expect(rfcSecret()->toBase32())->toBe('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')
        ->and(TotpSecret::fromBase32('gezd gnbv gy3t qojq gezd gnbv gy3t qojq')->bytes())->toBe('12345678901234567890')
        ->and(TotpSecret::fromBase32('GEZDGNBVGY3TQOJQGEZDGNBVGY======')->bytes())->toBe('1234567890123456');
});

it('goes through base32 and back whatever the length', function (int $length): void {
    $bytes = substr(hash('sha512', 'seed', true), 0, $length);

    expect(TotpSecret::fromBase32(TotpSecret::fromBytes($bytes)->toBase32())->bytes())->toBe($bytes);
})->with([[16], [17], [18], [19], [20], [32], [64]]);

it('writes the last partial group of a key', function (): void {
    expect(TotpSecret::fromBytes(str_repeat("\xFF", 16))->toBase32())->toBe(str_repeat('7', 25).'4');
});

it('refuses a key that is not usable', function (string $encoded, string $message): void {
    expect(fn () => TotpSecret::fromBase32($encoded))->toThrow(InvalidTotpSecretException::class, $message);
})->with([
    'not base32' => ['GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJ1', 'not valid base32'],
    'a final line break' => ["GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ\n", 'not valid base32'],
    'too short' => ['GEZDGNBVGY3TQOJQGEZDGNBV', 'at least 16 bytes'],
    'empty' => ['', 'at least 16 bytes'],
]);
