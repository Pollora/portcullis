<?php

declare(strict_types=1);

use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\SwitchablePasswordlessSetting;

function trustingFor(int $days, InMemorySecondFactorStore $factors, FrozenClock $clock, bool $enabled = true, bool $passwordless = false, bool $passkeys = true): TrustedBrowsers
{
    $policy = new class(new TwoFactorPolicy($enabled, [], 14, false, $days, passkeys: $passkeys)) implements TwoFactorPolicyPort
    {
        public function __construct(private readonly TwoFactorPolicy $value) {}

        public function policy(): TwoFactorPolicy
        {
            return $this->value;
        }
    };

    $setting = new SwitchablePasswordlessSetting;
    $setting->on = $passwordless;

    return new TrustedBrowsers($factors, $policy, $clock, $setting, $factors);
}

beforeEach(function (): void {
    $this->factors = new InMemorySecondFactorStore;
    $this->clock = new FrozenClock(1_000_000);
});

it('gives each browser its own token and keeps only hashes', function (): void {
    $browsers = trustingFor(30, $this->factors, $this->clock);
    [$first] = $browsers->trust(7, 'print') ?? ['', 0];
    [$second, $ends] = $browsers->trust(7, 'print') ?? ['', 0];

    expect($first)->toMatch('/^[0-9a-f]{64}$/D')
        ->and($second)->not->toBe($first)
        ->and($ends)->toBe(1_000_000 + 30 * 86400)
        ->and(array_keys($this->factors->trustedBrowsers(7)))->toBe([hash('sha256', $first), hash('sha256', $second)])
        ->and($browsers->trusts(7, $first, 'print'))->toBeTrue()
        ->and($browsers->trusts(8, $first, 'print'))->toBeFalse()
        ->and($browsers->trusts(7, null, 'print'))->toBeFalse()
        ->and($browsers->trusts(7, $first, 'other'))->toBeFalse()
        ->and($browsers->count(7))->toBe(2);
});

it('offers no trust when the policy gives none', function (int $days, bool $enabled): void {
    $browsers = trustingFor($days, $this->factors, $this->clock, $enabled);

    expect($browsers->days())->toBe(0)
        ->and($browsers->trust(7, 'print'))->toBeNull()
        ->and($this->factors->trustedBrowsers(7))->toBe([]);
})->with(['no days' => [0, true], 'second step off' => [30, false]]);

it('keeps ten browsers, the oldest making way', function (): void {
    $browsers = trustingFor(30, $this->factors, $this->clock);
    $tokens = [];

    for ($browser = 0; $browser < 11; $browser++) {
        $tokens[] = ($browsers->trust(7, 'print') ?? [''])[0];
        $this->clock->advance(1);
    }

    expect($browsers->count(7))->toBe(10)
        ->and($browsers->trusts(7, $tokens[0], 'print'))->toBeFalse()
        ->and($browsers->trusts(7, $tokens[1], 'print'))->toBeTrue();
});

it('drops what was trusted under another password', function (): void {
    $browsers = trustingFor(30, $this->factors, $this->clock);
    $browsers->trust(7, 'old');
    $browsers->trust(7, 'new');

    expect($browsers->count(7))->toBe(1)->and($this->factors->trustedPassword(7))->toBe('new');
});

it('follows a rewritten hash only from the password that was trusted', function (): void {
    $browsers = trustingFor(30, $this->factors, $this->clock);
    $browsers->trust(7, 'first');

    $browsers->follow(7, 'unrelated', 'second');

    expect($this->factors->trustedPassword(7))->toBe('first');

    $browsers->follow(7, 'first', 'second');

    expect($this->factors->trustedPassword(7))->toBe('second')->and($browsers->count(7))->toBe(1);
});

it('spares nothing to an account whose passkey signs it in alone', function (): void {
    [$token] = trustingFor(30, $this->factors, $this->clock)->trust(7, 'print') ?? [''];
    $this->factors->addPasskey(7, new Passkey('key', 'cose', 0, 'example.test', 'Phone', 0));
    $browsers = trustingFor(30, $this->factors, $this->clock, passwordless: true);

    expect($browsers->daysFor(7))->toBe(0)
        ->and($browsers->trusts(7, $token, 'print'))->toBeFalse()
        ->and($browsers->trust(7, 'print'))->toBeNull()
        ->and($browsers->count(7))->toBe(0)
        ->and($browsers->days())->toBe(30);
});

it('keeps trusting browsers where a passkey cannot stand for the password', function (Closure $arrange, bool $passwordless, bool $passkeys): void {
    $arrange($this->factors);
    [$token] = trustingFor(30, $this->factors, $this->clock)->trust(7, 'print') ?? [''];
    $browsers = trustingFor(30, $this->factors, $this->clock, passwordless: $passwordless, passkeys: $passkeys);

    expect($browsers->daysFor(7))->toBe(30)
        ->and($browsers->trusts(7, $token, 'print'))->toBeTrue()
        ->and($browsers->count(7))->toBe(1);
})->with([
    'passwordless sign-in off' => [fn (InMemorySecondFactorStore $factors) => $factors->addPasskey(7, new Passkey('key', 'cose', 0, 'example.test', 'Phone', 0)), false, true],
    'passkeys off' => [fn (InMemorySecondFactorStore $factors) => $factors->addPasskey(7, new Passkey('key', 'cose', 0, 'example.test', 'Phone', 0)), true, false],
    'no passkey' => [fn (InMemorySecondFactorStore $factors) => null, true, true],
    'an authenticator app beside the passkey' => [function (InMemorySecondFactorStore $factors): void {
        $factors->addPasskey(7, new Passkey('key', 'cose', 0, 'example.test', 'Phone', 0));
        $factors->saveTotp(7, 'sealed', 0);
    }, true, true],
]);
