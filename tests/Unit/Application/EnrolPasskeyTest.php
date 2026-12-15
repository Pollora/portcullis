<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WebAuthn\LibraryPasskeyVerifier;
use Pollora\Portcullis\Application\Service\EnrolPasskey;
use Pollora\Portcullis\Application\Service\PasskeyChallenges;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyEnrolment;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;
use Pollora\Portcullis\Tests\Support\SoftwareAuthenticator;

beforeEach(function (): void {
    $this->store = new InMemorySecondFactorStore;
    $this->clock = new FrozenClock(1_000_000);
    $this->events = new RecordingSecondFactorEvents;
    $this->challenges = new PasskeyChallenges($this->store, $this->clock);
    $this->party = PasskeyRelyingParty::at('https://example.com/wp-login.php');
    $policy = new class implements TwoFactorPolicyPort
    {
        public function policy(): TwoFactorPolicy
        {
            return new TwoFactorPolicy(true, [], 14, false, 30);
        }
    };
    $this->browsers = new TrustedBrowsers($this->store, $policy, $this->clock);
    $this->enrolWith = fn (PasskeyVerifierPort $verifier): EnrolPasskey => new EnrolPasskey($this->store, $verifier, $this->challenges, $this->clock, $this->browsers, $this->events);
    $this->created = new Passkey('credential', 'cose', 3, 'ignored.example', 'ignored', 5, 9, ['usb'], 'aaguid');
});

it('adds the key a browser created, named and dated here, and says so', function (): void {
    $this->store->saveTrustedBrowsers(7, ['browser' => 2_000_000], 'hash');
    $enrol = ($this->enrolWith)($verifier = new ScriptedPasskeyVerifier($this->created));
    $options = $enrol->options(7, 'session', $this->party, 'Bee & Co', 'ada', 'Ada');
    $this->clock->advance(30);

    expect($enrol->confirm(7, '{}', 'session', $this->party, " Ada's\nlaptop ", 'Passkey'))->toBe(PasskeyEnrolment::Added)
        ->and($enrol->keys(7))->toEqual([new Passkey('credential', 'cose', 3, 'example.com', "Ada's laptop", 1_000_030, null, ['usb'], 'aaguid')])
        ->and($verifier->ceremonies[0]->challenge)->toBe(Passkey::decode($options['challenge']))
        ->and($verifier->ceremonies[0]->origins)->toBe(['https://example.com'])
        ->and($this->store->trustedBrowsers(7))->toBe([])
        ->and($this->events->heard)->toBe([['enabled with passkey', 7]]);
});

it('names the key by default when nothing is typed', function (): void {
    $enrol = ($this->enrolWith)(new ScriptedPasskeyVerifier($this->created));
    $enrol->options(7, 'session', $this->party, 'Site', 'ada', 'Ada');

    $enrol->confirm(7, '{}', 'session', $this->party, '  ', 'Passkey');

    expect($enrol->keys(7)[0]->name)->toBe('Passkey');
});

it('hands the browser the options of this account, without the keys it already has', function (): void {
    $this->store->addPasskey(7, new Passkey('known', 'cose', 0, 'example.com', 'Phone', 1));
    $enrol = ($this->enrolWith)(new ScriptedPasskeyVerifier(null));

    $options = $enrol->options(7, 'session', $this->party, 'Bee & Co', 'ada', 'Ada Lovelace');

    expect($options['rp'])->toBe(['name' => 'Bee & Co', 'id' => 'example.com'])
        ->and($options['user'])->toBe(['id' => Passkey::encode($this->store->passkeyUserHandle(7)), 'name' => 'ada', 'displayName' => 'Ada Lovelace'])
        ->and($options['excludeCredentials'][0]['id'])->toBe(Passkey::encode('known'))
        ->and(strlen((string) Passkey::decode($options['challenge'])))->toBe(32);
});

it('keeps nothing the verifier refuses, and the challenge is spent', function (): void {
    $enrol = ($this->enrolWith)(new ScriptedPasskeyVerifier(null));
    $enrol->options(7, 'session', $this->party, 'Site', 'ada', 'Ada');

    expect($enrol->confirm(7, '{}', 'session', $this->party, '', 'Passkey'))->toBe(PasskeyEnrolment::Rejected)
        ->and($this->store->passkeyChallenge(7))->toBeNull()
        ->and($enrol->keys(7))->toBe([])
        ->and($this->events->heard)->toBe([]);
});

it('refuses an answer without a challenge of its own, before asking the verifier', function (Closure $meanwhile): void {
    $enrol = ($this->enrolWith)($verifier = new ScriptedPasskeyVerifier($this->created));
    $enrol->options(7, 'session', $this->party, 'Site', 'ada', 'Ada');
    $meanwhile($this);

    expect($enrol->confirm(7, '{}', 'session', $this->party, '', 'Passkey'))->toBe(PasskeyEnrolment::Rejected)
        ->and($verifier->ceremonies)->toBe([])
        ->and($enrol->keys(7))->toBe([]);
})->with([
    'already answered' => [fn ($test) => $test->challenges->take(7, PasskeyChallenges::ENROL, 'session')],
    'issued to another session' => [fn ($test) => $test->challenges->issue(7, PasskeyChallenges::ENROL, 'other session')],
    'issued for a sign-in' => [fn ($test) => $test->challenges->issue(7, PasskeyChallenges::SIGN_IN, 'session')],
    'expired' => [fn ($test) => $test->clock->advance(PasskeyChallenges::LIFETIME + 1)],
    'forgotten' => [fn ($test) => $test->store->forget(7)],
]);

it('says when the account already has that key, and changes nothing', function (): void {
    $this->store->addPasskey(7, new Passkey('credential', 'other', 0, 'example.com', 'Phone', 1));
    $this->store->saveTrustedBrowsers(7, ['browser' => 2_000_000], 'hash');
    $enrol = ($this->enrolWith)(new ScriptedPasskeyVerifier($this->created));
    $enrol->options(7, 'session', $this->party, 'Site', 'ada', 'Ada');

    expect($enrol->confirm(7, '{}', 'session', $this->party, '', 'Passkey'))->toBe(PasskeyEnrolment::AlreadyKnown)
        ->and($enrol->keys(7)[0]->name)->toBe('Phone')
        ->and($this->store->trustedBrowsers(7))->not->toBe([])
        ->and($this->events->heard)->toBe([]);
});

it('adds a key a real authenticator created, through the library', function (): void {
    $enrol = ($this->enrolWith)(new LibraryPasskeyVerifier);
    $authenticator = new SoftwareAuthenticator;
    $authenticator->likeBrowsers = true;
    $options = $enrol->options(7, 'session', $this->party, 'Site', 'ada', 'Ada');

    $answer = $authenticator->create((string) Passkey::decode($options['challenge']), 'example.com');

    expect($enrol->isAvailable())->toBeTrue()
        ->and($enrol->confirm(7, $answer, 'session', $this->party, 'Laptop', 'Passkey'))->toBe(PasskeyEnrolment::Added)
        ->and($enrol->keys(7)[0]->id)->toBe($authenticator->id)
        ->and($enrol->confirm(7, $answer, 'session', $this->party, 'Laptop', 'Passkey'))->toBe(PasskeyEnrolment::Rejected);
});

it('says whether answers can be checked here', function (): void {
    expect(($this->enrolWith)(new ScriptedPasskeyVerifier(null, false))->isAvailable())->toBeFalse();
});

it('removes one key of the account, given as the screen shows it', function (): void {
    $this->store->addPasskey(7, new Passkey("\x00one", 'cose', 0, 'example.com', 'One', 1));
    $this->store->addPasskey(7, new Passkey('two', 'cose', 0, 'example.com', 'Two', 2));
    $enrol = ($this->enrolWith)(new ScriptedPasskeyVerifier(null));

    expect($enrol->remove(7, Passkey::encode("\x00one")))->toBeTrue()
        ->and($enrol->remove(7, Passkey::encode("\x00one")))->toBeFalse()
        ->and($enrol->remove(7, '!not base64url'))->toBeFalse()
        ->and($enrol->remove(7, ''))->toBeFalse()
        ->and(array_map(static fn (Passkey $key): string => $key->name, $enrol->keys(7)))->toBe(['Two']);
});

it('keeps what the authenticator said about holding the key itself', function (?bool $discoverable): void {
    $created = new Passkey('credential', 'cose', 3, 'ignored.example', 'ignored', 5, 9, [], '', $discoverable);
    $enrol = ($this->enrolWith)(new ScriptedPasskeyVerifier($created));
    $enrol->options(7, 'session', $this->party, 'Site', 'ada', 'Ada');

    $enrol->confirm(7, '{}', 'session', $this->party, 'Key', 'Passkey');

    expect($enrol->keys(7)[0]->discoverable)->toBe($discoverable);
})->with([[true], [false], [null]]);
