<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WebAuthn\LibraryPasskeyVerifier;
use Pollora\Portcullis\Application\Service\AnonymousPasskeyChallenges;
use Pollora\Portcullis\Application\Service\SignInWithoutPassword;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyClaim;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAnonymousChallengeStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;
use Pollora\Portcullis\Tests\Support\SoftwareAuthenticator;

beforeEach(function (): void {
    $this->store = new InMemorySecondFactorStore;
    $this->clock = new FrozenClock(1_000_000);
    $this->anonymous = new InMemoryAnonymousChallengeStore;
    $this->party = PasskeyRelyingParty::at('https://example.com/wp-login.php') ?? throw new RuntimeException('No relying party.');
    $this->signInWith = fn (PasskeyVerifierPort $verifier): SignInWithoutPassword => new SignInWithoutPassword($this->store, $this->store, $verifier, new AnonymousPasskeyChallenges($this->anonymous, $this->clock), $this->clock);
    $this->key = new Passkey('credential', 'cose', 4, 'example.com', 'Phone', 10);
    $this->store->addPasskey(7, $this->key);
    $this->handle = $this->store->passkeyUserHandle(7);
    // A key a software authenticator really made, registered the way the browser would have.
    $this->register = function (int $userId, SoftwareAuthenticator $authenticator): void {
        $challenge = random_bytes(32);
        $made = (new LibraryPasskeyVerifier)->register($authenticator->create($challenge, 'example.com'), $this->party->ceremony($challenge), $this->store->passkeyUserHandle($userId)) ?? throw new RuntimeException('Not registered.');
        $this->store->addPasskey($userId, new Passkey($made->id, $made->publicKey, $made->counter, 'example.com', 'Laptop', 10));
    };
    $this->answer = fn (string $credential = 'credential', ?string $handle = null): string => (string) json_encode([
        'id' => Passkey::encode($credential),
        'rawId' => Passkey::encode($credential),
        'response' => ['userHandle' => Passkey::encode($handle ?? $this->handle)],
    ]);
});

it('hands the browser a challenge and no key, so that the page says nothing about any account', function (): void {
    $this->store->addPasskey(8, new Passkey('other', 'cose', 0, 'example.com', 'Key', 1));

    $given = ($this->signInWith)(new ScriptedPasskeyVerifier)->options($this->party);

    expect($given['options']['allowCredentials'])->toBe([])
        ->and($given['options']['rpId'])->toBe('example.com')
        ->and($given['options']['userVerification'])->toBe('required')
        ->and(strlen((string) Passkey::decode($given['options']['challenge'])))->toBe(32)
        ->and($given['token'])->toMatch('/^[0-9a-f]{64}$/D')
        ->and($this->anonymous->values)->toHaveCount(1);
});

it('says whether answers can be checked', function (bool $available): void {
    expect(($this->signInWith)(new ScriptedPasskeyVerifier(available: $available))->isAvailable())->toBe($available);
})->with([[true], [false]]);

it('finds the account and the key an answer names', function (): void {
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier);
    $given = $signIn->options($this->party);

    $claim = $signIn->claim(($this->answer)(), $given['token'], $this->party);

    expect($claim)->toBeInstanceOf(PasskeyClaim::class)
        ->and($claim->userId)->toBe(7)
        ->and($claim->key)->toEqual($this->key)
        ->and($claim->challenge)->toBe(Passkey::decode($given['options']['challenge']));
});

it('spends the challenge whatever comes of the answer', function (): void {
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier);
    $given = $signIn->options($this->party);

    expect($signIn->claim('nope', $given['token'], $this->party))->toBeNull()
        ->and($signIn->claim(($this->answer)(), $given['token'], $this->party))->toBeNull()
        ->and($this->anonymous->values)->toBe([]);
});

it('names no one for an answer it cannot place', function (string $case): void {
    $this->store->addPasskey(7, new Passkey('elsewhere', 'cose', 0, 'other.example', 'Laptop', 11));
    $this->store->addPasskey(7, new Passkey('hidden', 'cose', 0, 'example.com', 'Security key', 12, null, [], '', false));
    $this->store->addPasskey(8, new Passkey('theirs', 'cose', 0, 'example.com', 'Phone', 13));
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier);
    $answers = [
        'a handle no account has' => ($this->answer)('credential', random_bytes(32)),
        'a key of another account' => ($this->answer)('theirs'),
        'a key of this account made for another domain' => ($this->answer)('elsewhere'),
        'a key that is not kept by its authenticator' => ($this->answer)('hidden'),
        'a key nobody has' => ($this->answer)('unknown'),
        'no handle' => (string) json_encode(['id' => Passkey::encode('credential'), 'rawId' => Passkey::encode('credential')]),
        'no key' => (string) json_encode(['response' => ['userHandle' => Passkey::encode($this->handle)]]),
    ];

    expect($signIn->claim($answers[$case], $signIn->options($this->party)['token'], $this->party))->toBeNull();
})->with([
    'a handle no account has', 'a key of another account', 'a key of this account made for another domain',
    'a key that is not kept by its authenticator', 'a key nobody has', 'no handle', 'no key',
]);

it('names no one for a token it was not given, or twice', function (): void {
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier);
    $given = $signIn->options($this->party);

    expect($signIn->claim(($this->answer)(), str_repeat('a', 64), $this->party))->toBeNull()
        ->and($signIn->claim(($this->answer)(), $given['token'], $this->party))->toBeInstanceOf(PasskeyClaim::class)
        ->and($signIn->claim(($this->answer)(), $given['token'], $this->party))->toBeNull();
});

it('offers a key whose authenticator never said whether it keeps it', function (?bool $discoverable, bool $found): void {
    $this->store->addPasskey(9, new Passkey('known', 'cose', 0, 'example.com', 'Key', 1, null, [], '', $discoverable));
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier);

    $claim = $signIn->claim(($this->answer)('known', $this->store->passkeyUserHandle(9)), $signIn->options($this->party)['token'], $this->party);

    expect($claim instanceof PasskeyClaim)->toBe($found);
})->with([[true, true], [null, true], [false, false]]);

it('proves the account with a real signature, once, and keeps the counter', function (): void {
    $verifier = new LibraryPasskeyVerifier;
    $authenticator = new SoftwareAuthenticator;
    $authenticator->likeBrowsers = true;
    ($this->register)(7, $authenticator);
    $signIn = ($this->signInWith)($verifier);
    $given = $signIn->options($this->party);
    $answer = $authenticator->get((string) Passkey::decode($given['options']['challenge']), 'example.com', $this->handle);

    $claim = $signIn->claim($answer, $given['token'], $this->party);

    expect($claim)->toBeInstanceOf(PasskeyClaim::class)
        ->and($signIn->prove($claim, $answer, $this->party))->toBeTrue()
        ->and($this->store->passkeys(7)[1]->counter)->toBe(1)
        ->and($this->store->passkeys(7)[1]->usedAt)->toBe(1_000_000)
        ->and($signIn->prove($claim, $answer, $this->party))->toBeFalse();
});

it('refuses a signature made for the account of someone else', function (): void {
    $authenticator = new SoftwareAuthenticator;
    $authenticator->likeBrowsers = true;
    ($this->register)(7, $authenticator);
    $signIn = ($this->signInWith)(new LibraryPasskeyVerifier);
    $given = $signIn->options($this->party);
    $answer = $authenticator->get((string) Passkey::decode($given['options']['challenge']), 'example.com', $this->store->passkeyUserHandle(8));

    // The handle names account 8, which has no such key.
    expect($signIn->claim($answer, $given['token'], $this->party))->toBeNull();
});

it('refuses what the verifier refuses, a counter that went back, and a key changed meanwhile', function (?int $counter, bool $changed, bool $proved): void {
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier(counter: $counter));
    $given = $signIn->options($this->party);
    $claim = $signIn->claim(($this->answer)(), $given['token'], $this->party);

    if ($changed) {
        $this->store->replacePasskey(7, $this->key, $this->key->usedAt(9, 5));
    }

    expect($signIn->prove($claim, '{}', $this->party))->toBe($proved);
})->with([
    'accepted' => [5, false, true],
    'refused by the verifier' => [null, false, false],
    'a counter that went back' => [4, false, false],
    'changed by another request' => [5, true, false],
]);
