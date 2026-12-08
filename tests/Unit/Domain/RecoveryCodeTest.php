<?php

declare(strict_types=1);

use Pollora\Portcullis\Domain\Model\RecoveryCode;

it('draws one character per byte, from an alphabet without look-alikes', function (): void {
    $bytes = "\x00\x01\x07\x08\x0D\x0E\x17\x18\x1F\x20\x21\xFF\xE0\x02\x03\x04";

    expect(RecoveryCode::fromRandomBytes($bytes))->toBe('ABHJPQZ29AB9ACDE');
});

it('groups a code by four', function (): void {
    expect(RecoveryCode::format('ABCDEFGHJKLMNPQR'))->toBe('ABCD-EFGH-JKLM-NPQR');
});

it('reads a code however it is typed', function (string $typed, string $expected): void {
    expect(RecoveryCode::normalise($typed))->toBe($expected);
})->with([
    ['abcd-efgh-jklm-npqr', 'ABCDEFGHJKLMNPQR'],
    ['ABCD EFGH JKLM NPQR', 'ABCDEFGHJKLMNPQR'],
    'a Two-Factor backup code' => ['1234 5678', '12345678'],
]);

it('refuses what cannot be a recovery code', function (string $typed): void {
    expect(RecoveryCode::normalise($typed))->toBeNull();
})->with(['', '123456', '1234567', '123456789', 'ABCDEFGHJKLMNPQ', 'ABCDEFGHJKLMNPQRS', 'ABCDEFGHJKLMNPQ0', 'ABCDEFGHJKLMNPQI', "ABCDEFGHJKLMNPQR\n"]);
