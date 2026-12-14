<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WebAuthn\LibraryPasskeyVerifier;
use Pollora\Portcullis\Application\Service\EnrolPasskey;
use Pollora\Portcullis\Application\Service\PasskeyChallenges;
use Pollora\Portcullis\Application\Service\SignInWithPasskey;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyCeremony;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;
use Pollora\Portcullis\Tests\Support\SoftwareAuthenticator;

/**
 * The challenge the browser is handed, in bytes.
 *
 * @param  array<string, mixed>|null  $options
 */
function challengeOf(?array $options): string
{
    $challenge = $options['challenge'] ?? null;

    return is_string($challenge) ? (string) Passkey::decode($challenge) : '';
}

beforeEach(function (): void {
    $this->store = new InMemorySecondFactorStore;
    $this->clock = new FrozenClock(1_000_000);
    $this->challenges = new PasskeyChallenges($this->store, $this->clock);
    $this->party = PasskeyRelyingParty::at('https://example.com/wp-login.php');
    $this->signInWith = fn (PasskeyVerifierPort $verifier): SignInWithPasskey => new SignInWithPasskey($this->store, $verifier, $this->challenges, $this->clock);
    $this->key = new Passkey('credential', 'cose', 4, 'example.com', 'Phone', 10, null, ['hybrid'], 'aaguid');
    $this->store->addPasskey(7, $this->key);
    $this->answer = json_encode(['id' => Passkey::encode('credential'), 'rawId' => Passkey::encode('credential')]);
});

it('asks the browser for the keys of this domain only', function (): void {
    $this->store->addPasskey(7, new Passkey('elsewhere', 'cose', 0, 'other.example', 'Laptop', 11));
    $this->store->addPasskey(7, new Passkey('second', 'cose', 0, 'example.com', 'Key', 12));

    $options = ($this->signInWith)(new ScriptedPasskeyVerifier)->options(7, 'pending', $this->party);

    expect($options['rpId'])->toBe('example.com')
        ->and($options['userVerification'])->toBe('required')
        ->and($options['allowCredentials'])->toBe([
            ['type' => 'public-key', 'id' => Passkey::encode('credential'), 'transports' => ['hybrid']],
            ['type' => 'public-key', 'id' => Passkey::encode('second')],
        ])
        ->and(strlen((string) Passkey::decode($options['challenge'])))->toBe(32)
        ->and($this->store->passkeyChallenge(7))->toStartWith('sign-in:'.hash('sha256', 'pending').':');
});

it('issues no challenge to an account without a key for this domain', function (): void {
    $this->store->removePasskey(7, 'credential');
    $this->store->addPasskey(7, new Passkey('elsewhere', 'cose', 0, 'other.example', 'Laptop', 11));

    expect(($this->signInWith)(new ScriptedPasskeyVerifier)->options(7, 'pending', $this->party))->toBeNull()
        ->and($this->store->passkeyChallenge(7))->toBeNull();
});

it('accepts a signature of a key of the account, and keeps its counter and the time', function (): void {
    $signIn = ($this->signInWith)($verifier = new ScriptedPasskeyVerifier(counter: 5));
    $options = $signIn->options(7, 'pending', $this->party);
    $this->clock->advance(20);

    expect($signIn->confirm(7, (string) $this->answer, 'pending', $this->party))->toBeTrue()
        ->and($this->store->passkeys(7))->toEqual([$this->key->usedAt(5, 1_000_020)])
        ->and($verifier->ceremonies[0]->challenge)->toBe(Passkey::decode($options['challenge']))
        ->and($verifier->ceremonies[0]->rpId)->toBe('example.com')
        ->and($verifier->answers)->toBe([$this->answer])
        ->and($this->store->passkeyChallenge(7))->toBeNull();
});

it('accepts a key that keeps no counter', function (): void {
    $this->store->removePasskey(7, 'credential');
    $this->store->addPasskey(7, $key = new Passkey('credential', 'cose', 0, 'example.com', 'Phone', 10));
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier(counter: 0));
    $signIn->options(7, 'pending', $this->party);

    expect($signIn->confirm(7, (string) $this->answer, 'pending', $this->party))->toBeTrue()
        ->and($this->store->passkeys(7)[0]->usedAt)->toBe(1_000_000);
});

it('refuses a counter that does not go up, a sign of a copied key', function (int $counter): void {
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier(counter: $counter));
    $signIn->options(7, 'pending', $this->party);

    expect($signIn->confirm(7, (string) $this->answer, 'pending', $this->party))->toBeFalse()
        ->and($this->store->passkeys(7))->toEqual([$this->key]);
})->with(['the same' => [4], 'lower' => [3], 'none any more' => [0]]);

it('refuses what the verifier refuses, and the challenge is spent', function (): void {
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier(counter: null));
    $signIn->options(7, 'pending', $this->party);

    expect($signIn->confirm(7, (string) $this->answer, 'pending', $this->party))->toBeFalse()
        ->and($this->store->passkeyChallenge(7))->toBeNull()
        ->and($this->store->passkeys(7))->toEqual([$this->key]);
});

it('checks nothing without the challenge issued to this sign-on', function (Closure $arrange): void {
    $signIn = ($this->signInWith)($verifier = new ScriptedPasskeyVerifier(counter: 5));
    $arrange->call($this, $signIn);

    expect($signIn->confirm(7, (string) $this->answer, 'pending', $this->party))->toBeFalse()
        ->and($verifier->answers)->toBe([]);
})->with([
    'none issued' => [function (): void {}],
    'issued to another sign-on' => [function (SignInWithPasskey $signIn): void {
        $signIn->options(7, 'other', $this->party);
    }],
    'issued to add a key' => [function (): void {
        $this->challenges->issue(7, PasskeyChallenges::ENROL, 'pending');
    }],
    'expired' => [function (SignInWithPasskey $signIn): void {
        $signIn->options(7, 'pending', $this->party);
        $this->clock->advance(PasskeyChallenges::LIFETIME + 1);
    }],
    'already answered' => [function (SignInWithPasskey $signIn): void {
        $signIn->options(7, 'pending', $this->party);
        $signIn->confirm(7, '{}', 'pending', $this->party);
    }],
]);

it('spends the challenge on an answer that names no key of the account', function (string $answer): void {
    $this->store->addPasskey(7, new Passkey('elsewhere', 'cose', 0, 'other.example', 'Laptop', 11));
    $signIn = ($this->signInWith)($verifier = new ScriptedPasskeyVerifier(counter: 5));
    $signIn->options(7, 'pending', $this->party);

    expect($signIn->confirm(7, $answer, 'pending', $this->party))->toBeFalse()
        ->and($verifier->answers)->toBe([])
        ->and($this->store->passkeyChallenge(7))->toBeNull();
})->with([
    'no identifier' => ['{}'],
    'an unknown key' => [(string) json_encode(['rawId' => Passkey::encode('unknown')])],
    'a key of another domain' => [(string) json_encode(['rawId' => Passkey::encode('elsewhere')])],
]);

it('refuses the answer whose key another request changed meanwhile', function (): void {
    $signIn = ($this->signInWith)(new ScriptedPasskeyVerifier(counter: 5));
    $signIn->options(7, 'pending', $this->party);
    $store = $this->store;
    $verifier = new class($store) implements PasskeyVerifierPort
    {
        public function __construct(private readonly InMemorySecondFactorStore $store) {}

        public function isAvailable(): bool
        {
            return true;
        }

        public function register(string $answer, PasskeyCeremony $ceremony, string $userHandle): ?Passkey
        {
            return null;
        }

        public function verify(string $answer, PasskeyCeremony $ceremony, Passkey $key, string $userHandle): int
        {
            // Another sign-on with the same key lands first.
            $this->store->replacePasskey(7, $key, $key->usedAt(6, 1));

            return 5;
        }
    };

    expect((new SignInWithPasskey($this->store, $verifier, $this->challenges, $this->clock))->confirm(7, (string) $this->answer, 'pending', $this->party))->toBeFalse()
        ->and($this->store->passkeys(7)[0]->counter)->toBe(6);
});

it('says whether answers can be checked here', function (bool $available): void {
    expect(($this->signInWith)(new ScriptedPasskeyVerifier(available: $available))->isAvailable())->toBe($available);
})->with([[true], [false]]);

it('signs in with a key the real library created and checks', function (): void {
    $this->store->removePasskey(7, 'credential');
    $verifier = new LibraryPasskeyVerifier;
    $policy = new class implements TwoFactorPolicyPort
    {
        public function policy(): TwoFactorPolicy
        {
            return new TwoFactorPolicy(true, [], 14, false, 30);
        }
    };
    $enrol = new EnrolPasskey($this->store, $verifier, $this->challenges, $this->clock, new TrustedBrowsers($this->store, $policy, $this->clock), new RecordingSecondFactorEvents);
    $authenticator = new SoftwareAuthenticator;
    $authenticator->likeBrowsers = true;
    $created = $enrol->options(7, 'session', $this->party, 'Site', 'ada', 'Ada');
    $enrol->confirm(7, $authenticator->create(challengeOf($created), 'example.com'), 'session', $this->party, 'Laptop', 'Passkey');
    $signIn = new SignInWithPasskey($this->store, $verifier, $this->challenges, $this->clock);

    $options = $signIn->options(7, 'pending', $this->party);
    $answer = $authenticator->get(challengeOf($options), 'example.com', $this->store->passkeyUserHandle(7));

    expect($signIn->confirm(7, $answer, 'pending', $this->party))->toBeTrue()
        ->and($this->store->passkeys(7)[0]->counter)->toBe(1)
        ->and($signIn->confirm(7, $answer, 'pending', $this->party))->toBeFalse();

    $signIn->options(7, 'pending', $this->party);

    expect($signIn->confirm(7, $answer, 'pending', $this->party))->toBeFalse();
});

it('takes an answer only for what it was asked for', function (string $asked, string $answered, bool $taken): void {
    $signIn = ($this->signInWith)($verifier = new ScriptedPasskeyVerifier(counter: 5));
    $signIn->options(7, 'flow', $this->party, $asked);

    expect($signIn->confirm(7, (string) $this->answer, 'flow', $this->party, $answered))->toBe($taken)
        ->and($verifier->answers)->toHaveCount($taken ? 1 : 0);
})->with([
    'a change, confirmed' => [PasskeyChallenges::CONFIRM, PasskeyChallenges::CONFIRM, true],
    'a change, as a sign-on' => [PasskeyChallenges::CONFIRM, PasskeyChallenges::SIGN_IN, false],
    'a sign-on, as a change' => [PasskeyChallenges::SIGN_IN, PasskeyChallenges::CONFIRM, false],
]);

it('issues the challenge for what it is asked', function (): void {
    ($this->signInWith)(new ScriptedPasskeyVerifier)->options(7, 'flow', $this->party, PasskeyChallenges::CONFIRM);

    expect($this->store->passkeyChallenge(7))->toStartWith('confirm:'.hash('sha256', 'flow').':');
});
