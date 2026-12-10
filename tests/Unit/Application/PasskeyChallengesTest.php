<?php

declare(strict_types=1);

use Pollora\Portcullis\Application\Service\PasskeyChallenges;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;

beforeEach(function (): void {
    $this->store = new InMemorySecondFactorStore;
    $this->clock = new FrozenClock(1_000_000);
    $this->challenges = new PasskeyChallenges($this->store, $this->clock);
});

it('keeps only a hash of the flow, the purpose and the expiry beside the challenge', function (): void {
    $challenge = $this->challenges->issue(7, PasskeyChallenges::ENROL, 'session');

    expect(strlen($challenge))->toBe(32)
        ->and($this->store->passkeyChallenge(7))->toBe('enrol:'.hash('sha256', 'session').':'.(1_000_000 + PasskeyChallenges::LIFETIME).':'.Passkey::encode($challenge))
        ->and($this->challenges->issue(7, PasskeyChallenges::ENROL, 'session'))->not->toBe($challenge);
});

it('gives the challenge back until the last second of its life, once', function (): void {
    $challenge = $this->challenges->issue(7, PasskeyChallenges::SIGN_IN, 'token');
    $this->clock->advance(PasskeyChallenges::LIFETIME);

    expect($this->challenges->take(7, PasskeyChallenges::SIGN_IN, 'token'))->toBe($challenge)
        ->and($this->challenges->take(7, PasskeyChallenges::SIGN_IN, 'token'))->toBeNull();
});

it('spends an expired challenge without giving it', function (): void {
    $this->challenges->issue(7, PasskeyChallenges::SIGN_IN, 'token');
    $this->clock->advance(PasskeyChallenges::LIFETIME + 1);

    expect($this->challenges->take(7, PasskeyChallenges::SIGN_IN, 'token'))->toBeNull()
        ->and($this->store->passkeyChallenge(7))->toBeNull();
});

it('leaves a challenge of another flow or purpose where it is', function (string $purpose, string $flow): void {
    $this->challenges->issue(7, PasskeyChallenges::ENROL, 'session');

    expect($this->challenges->take(7, $purpose, $flow))->toBeNull()
        ->and($this->store->passkeyChallenge(7))->not->toBeNull();
})->with([
    'another flow' => [PasskeyChallenges::ENROL, 'other'],
    'another purpose' => [PasskeyChallenges::SIGN_IN, 'session'],
]);

it('reads nothing from a stored value it did not write', function (string $stored): void {
    $this->store->savePasskeyChallenge(7, str_replace('HASH', hash('sha256', 'session'), $stored));

    expect($this->challenges->take(7, PasskeyChallenges::ENROL, 'session'))->toBeNull();
})->with([
    'nothing else' => ['enrol'],
    'no challenge' => ['enrol:HASH:2000000:'],
    'no expiry' => ['enrol:HASH::AAAA'],
    'expiry not a number' => ['enrol:HASH:soon:AAAA'],
    'short hash' => ['enrol:abc:2000000:AAAA'],
    'challenge not base64url' => ['enrol:HASH:2000000:AA+A'],
    'challenge of an impossible length' => ['enrol:HASH:2000000:AAAAA'],
    'trailing line' => ["enrol:HASH:2000000:AAAA\n"],
]);
