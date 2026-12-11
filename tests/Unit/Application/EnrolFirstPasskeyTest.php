<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\EnrolFirstPasskey;
use Pollora\Portcullis\Application\Service\EnrolPasskey;
use Pollora\Portcullis\Application\Service\GenerateRecoveryCodes;
use Pollora\Portcullis\Application\Service\PasskeyChallenges;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;

beforeEach(function (): void {
    $this->store = new InMemorySecondFactorStore;
    $this->clock = new FrozenClock(1_000_000);
    $this->events = new RecordingSecondFactorEvents;
    $this->party = PasskeyRelyingParty::at('https://example.com/wp-login.php');
    $policy = new class implements TwoFactorPolicyPort
    {
        public function policy(): TwoFactorPolicy
        {
            return new TwoFactorPolicy(true, [], 14, false, 30);
        }
    };
    $this->verifier = new ScriptedPasskeyVerifier(new Passkey('credential', 'cose', 0, 'ignored', '', 0));
    $this->passkeys = new EnrolPasskey($this->store, $this->verifier, new PasskeyChallenges($this->store, $this->clock), $this->clock, new TrustedBrowsers($this->store, $policy, $this->clock), $this->events);
    $this->first = new EnrolFirstPasskey($this->passkeys, new GenerateRecoveryCodes($this->store, new WordPressRecoveryCodeHasher), $this->store);
});

it('keeps the first passkey of an account and makes its recovery codes, with one event', function (): void {
    $options = $this->first->options(7, 'flow', $this->party, 'Bee & Co', 'ada', 'Ada');

    $codes = $this->first->confirm(7, '{}', 'flow', $this->party, 'Laptop', 'Passkey');

    expect($options['rp']['id'] ?? null)->toBe('example.com')
        ->and($codes)->toHaveCount(10)
        ->and($this->store->recoveryCodeHashes(7))->toHaveCount(10)
        ->and($this->store->passkeys(7)[0]->name)->toBe('Laptop')
        ->and($this->events->heard)->toBe([['enabled with passkey', 7]]);
});

it('says whether the library can check answers', function (bool $available): void {
    $this->verifier->available = $available;

    expect($this->first->isAvailable())->toBe($available);
})->with([[true], [false]]);

it('is only for an account without a second factor', function (): void {
    expect($this->first->allows(7))->toBeTrue();

    $this->store->enableEmail(7);

    expect($this->first->allows(7))->toBeFalse()
        ->and($this->first->options(7, 'flow', $this->party, 'Site', 'ada', 'Ada'))->toBeNull()
        ->and($this->store->passkeyChallenge(7))->toBeNull();
});

it('gives no recovery codes to an account that has a second factor, even with a challenge', function (): void {
    $this->store->replaceRecoveryCodes(7, ['kept']);
    // Issued the way an account that already has a second factor adds a passkey.
    $this->passkeys->options(7, 'flow', $this->party, 'Site', 'ada', 'Ada');
    $this->store->enableEmail(7);

    expect($this->first->confirm(7, '{}', 'flow', $this->party, '', 'Passkey'))->toBeNull()
        ->and($this->verifier->answers)->toBe([])
        ->and($this->store->passkeys(7))->toBe([])
        ->and($this->store->recoveryCodeHashes(7))->toBe(['kept'])
        ->and($this->events->heard)->toBe([]);
});

it('makes no recovery codes when the key is not kept', function (Closure $spoil): void {
    $this->first->options(7, 'flow', $this->party, 'Site', 'ada', 'Ada');
    $spoil->call($this);

    expect($this->first->confirm(7, '{}', 'flow', $this->party, '', 'Passkey'))->toBeNull()
        ->and($this->store->recoveryCodeHashes(7))->toBe([])
        ->and($this->events->heard)->toBe([]);
})->with([
    'refused by the verifier' => [function (): void {
        $this->verifier->created = null;
    }],
    'already on the account' => [function (): void {
        $this->store->addPasskey(7, new Passkey('credential', 'cose', 0, 'example.com', 'Phone', 0));
        // Kept by another request meanwhile: the account no longer looks unprotected to the check.
        $this->first = new EnrolFirstPasskey($this->passkeys, new GenerateRecoveryCodes($this->store, new WordPressRecoveryCodeHasher), new InMemorySecondFactorStore);
    }],
    'answered for another flow' => [function (): void {
        $this->first->options(7, 'other flow', $this->party, 'Site', 'ada', 'Ada');
    }],
]);

it('takes an answer once', function (): void {
    $this->first->options(7, 'flow', $this->party, 'Site', 'ada', 'Ada');
    $this->first->confirm(7, '{}', 'flow', $this->party, '', 'Passkey');

    $this->store->forget(7);

    expect($this->first->confirm(7, '{}', 'flow', $this->party, '', 'Passkey'))->toBeNull()
        ->and($this->verifier->answers)->toHaveCount(1);
});
