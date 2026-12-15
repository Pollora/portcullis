<?php

declare(strict_types=1);

use Pollora\Portcullis\Application\Service\AnonymousPasskeyChallenges;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAnonymousChallengeStore;

beforeEach(function (): void {
    $this->store = new InMemoryAnonymousChallengeStore;
    $this->clock = new FrozenClock(1_000_000);
    $this->challenges = new AnonymousPasskeyChallenges($this->store, $this->clock);
});

it('keeps only a hash of the token, and the expiry beside the challenge', function (): void {
    [$token, $challenge] = $this->challenges->issue();

    expect($token)->toMatch('/^[0-9a-f]{64}$/D')
        ->and(strlen($challenge))->toBe(32)
        ->and($this->store->values)->toBe([hash('sha256', $token) => (1_000_000 + AnonymousPasskeyChallenges::LIFETIME).':'.Passkey::encode($challenge)])
        ->and($this->store->lifetimes)->toBe([hash('sha256', $token) => AnonymousPasskeyChallenges::LIFETIME]);
});

it('never issues the same token or challenge twice', function (): void {
    [$first, $challenge] = $this->challenges->issue();
    [$second, $other] = $this->challenges->issue();

    expect($second)->not->toBe($first)
        ->and($other)->not->toBe($challenge);
});

it('gives the challenge back until the last second of its life, once', function (): void {
    [$token, $challenge] = $this->challenges->issue();
    $this->clock->advance(AnonymousPasskeyChallenges::LIFETIME);

    expect($this->challenges->take($token))->toBe($challenge)
        ->and($this->challenges->take($token))->toBeNull();
});

it('spends an expired challenge without giving it', function (): void {
    [$token] = $this->challenges->issue();
    $this->clock->advance(AnonymousPasskeyChallenges::LIFETIME + 1);

    expect($this->challenges->take($token))->toBeNull()
        ->and($this->store->values)->toBe([]);
});

it('gives nothing for a token that was never issued, or is not one', function (string $token): void {
    $this->challenges->issue();

    expect($this->challenges->take($token))->toBeNull()
        ->and($this->store->values)->toHaveCount(1);
})->with([
    'unknown' => [str_repeat('a', 64)],
    'empty' => [''],
    'too short' => [str_repeat('a', 63)],
    'too long' => [str_repeat('a', 65)],
    'not hexadecimal' => [str_repeat('z', 64)],
    'with a line break' => [str_repeat('a', 64)."\n"],
]);

it('gives the challenge to only one of two requests that answer it together', function (): void {
    [$token, $challenge] = $this->challenges->issue();
    $second = null;
    $this->store->beforeTake = function () use ($token, &$second): void {
        $this->store->beforeTake = null;
        $second = $this->challenges->take($token);
    };

    expect($this->challenges->take($token))->toBeNull()
        ->and($second)->toBe($challenge);
});

it('reads nothing from a stored value it did not write', function (string $stored): void {
    $token = str_repeat('b', 64);
    $this->store->save(hash('sha256', $token), $stored, 600);

    expect($this->challenges->take($token))->toBeNull();
})->with([
    'no expiry' => ['AAAA'],
    'no challenge' => ['2000000:'],
    'letters in the expiry' => ['soon:AAAA'],
    'not base64url' => ['2000000:***'],
    'a line break' => ["2000000:AAAA\n"],
]);
