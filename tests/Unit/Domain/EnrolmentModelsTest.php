<?php

declare(strict_types=1);

use Pollora\Portcullis\Domain\Model\LoginStep;
use Pollora\Portcullis\Domain\Model\OtpauthUri;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;

it('requires a second factor of the listed roles only, when enabled', function (): void {
    $policy = new TwoFactorPolicy(true, ['administrator']);

    expect($policy->requires(['editor', 'administrator']))->toBeTrue()
        ->and($policy->requires(['editor']))->toBeFalse()
        ->and($policy->requires([]))->toBeFalse()
        ->and((new TwoFactorPolicy(false, ['administrator']))->requires(['administrator']))->toBeFalse();
});

it('counts the grace in days, two weeks by default', function (): void {
    expect((new TwoFactorPolicy)->deadline(1000))->toBe(1000 + 14 * 86400)
        ->and((new TwoFactorPolicy(graceDays: 1))->deadline(0))->toBe(86400)
        ->and((new TwoFactorPolicy(graceDays: -3))->deadline(1000))->toBe(1000);
});

it('blocks a password alone for a code or a due enrolment', function (): void {
    expect(array_map(fn (LoginStep $step): bool => $step->blocksPasswordAlone(), LoginStep::cases()))->toBe([false, true, false, true]);
});

it('writes the address authenticator apps read', function (): void {
    $secret = TotpSecret::fromBytes('12345678901234567890');

    expect(OtpauthUri::for($secret, 'My: Site', ' ada '))
        ->toBe('otpauth://totp/My%20%20Site:ada?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=My%20%20Site&algorithm=SHA1&digits=6&period=30');
});
