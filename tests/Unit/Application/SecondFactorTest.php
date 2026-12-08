<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\ActivateTotp;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\EnrolAuthenticator;
use Pollora\Portcullis\Application\Service\GenerateRecoveryCodes;
use Pollora\Portcullis\Application\Service\RemoveSecondFactor;
use Pollora\Portcullis\Application\Service\RenewRecoveryCodes;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\RecoveryCode;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Domain\Model\Totp;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Tests\Support\ExplodingAttemptStore;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingMailbox;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

const FACTOR_SECRET = 'a-secret-long-enough-for-the-second-factor';

beforeEach(function (): void {
    $this->factors = new InMemorySecondFactorStore;
    $this->attempts = new InMemoryAttemptStore;
    $this->clock = new FrozenClock;
    $this->events = new RecordingSecondFactorEvents;
    $this->cipher = new SodiumSecretCipher(FACTOR_SECRET);
    $this->secret = TotpSecret::fromBytes('12345678901234567890');
    $this->mailbox = new RecordingMailbox;
    $this->verify = new VerifySecondFactor($this->factors, $this->cipher, new WordPressRecoveryCodeHasher, $this->attempts, new DeriveSubjects(FACTOR_SECRET), $this->clock, $this->events, new EmailCodes($this->factors, new WordPressRecoveryCodeHasher, $this->mailbox, $this->clock), new FilteredSecondFactorMethods(new WordPressHookRegistrar));
    $this->activate = new ActivateTotp($this->factors, $this->cipher, $this->clock);
    $this->issue = new GenerateRecoveryCodes($this->factors, new WordPressRecoveryCodeHasher);
});

function currentCode(TotpSecret $secret, FrozenClock $clock, int $offset = 0): string
{
    return Totp::codeAt($secret, intdiv($clock->now(), Totp::PERIOD) + $offset);
}

function wrongCode(TotpSecret $secret, FrozenClock $clock): string
{
    $near = array_map(fn (int $offset): string => currentCode($secret, $clock, $offset), [-1, 0, 1]);

    return array_values(array_diff(['000000', '111111', '222222', '333333'], $near))[0];
}

it('turns the authenticator on once a code proves the app holds the key', function (): void {
    expect($this->activate->activate(7, $this->secret, wrongCode($this->secret, $this->clock)))->toBeFalse()
        ->and($this->factors->totpSecret(7))->toBeNull()
        ->and($this->activate->activate(7, $this->secret, currentCode($this->secret, $this->clock)))->toBeTrue()
        ->and($this->factors->totpSecret(7))->toStartWith('v1:')
        ->and($this->factors->totpSecret(7))->not->toContain($this->secret->toBase32())
        ->and($this->factors->lastTotpStep(7))->toBe(intdiv($this->clock->now(), 30));
});

it('accepts a code once only, activation included', function (): void {
    $this->activate->activate(7, $this->secret, currentCode($this->secret, $this->clock));

    expect($this->verify->verify(7, currentCode($this->secret, $this->clock)))->toBe(SecondFactorOutcome::Rejected)
        ->and($this->verify->verify(7, currentCode($this->secret, $this->clock, 1)))->toBe(SecondFactorOutcome::Passed)
        ->and($this->verify->verify(7, currentCode($this->secret, $this->clock, 1)))->toBe(SecondFactorOutcome::Rejected);
});

it('refuses an account that set nothing up', function (): void {
    expect($this->verify->verify(7, '123456'))->toBe(SecondFactorOutcome::Rejected)
        ->and($this->verify->verify(7, 'ABCD-EFGH-JKLM-NPQR'))->toBe(SecondFactorOutcome::Rejected);
});

it('locks an account out after five wrong codes, and the right one no longer helps', function (): void {
    $this->activate->activate(7, $this->secret, currentCode($this->secret, $this->clock, -1));

    foreach (range(1, 5) as $attempt) {
        expect($this->verify->verify(7, wrongCode($this->secret, $this->clock)))->toBe(SecondFactorOutcome::Rejected);
    }

    expect($this->verify->verify(7, currentCode($this->secret, $this->clock)))->toBe(SecondFactorOutcome::LockedOut);

    $this->clock->advance(900);

    expect($this->verify->verify(7, currentCode($this->secret, $this->clock)))->toBe(SecondFactorOutcome::Passed);
});

it('makes the fourth lockout last a day', function (): void {
    foreach (range(1, 3) as $lockout) {
        foreach (range(1, 5) as $attempt) {
            $this->verify->verify(7, '123456');
        }

        $this->clock->advance(900);
    }

    foreach (range(1, 5) as $attempt) {
        $this->verify->verify(7, '123456');
    }

    $this->clock->advance(86399);

    expect($this->verify->verify(7, '123456'))->toBe(SecondFactorOutcome::LockedOut);

    $this->clock->advance(1);

    expect($this->verify->verify(7, '123456'))->toBe(SecondFactorOutcome::Rejected);
});

it('does not check the code of an attempt counted past the limit', function (): void {
    $this->activate->activate(7, $this->secret, currentCode($this->secret, $this->clock, -1));
    $subject = (new DeriveSubjects(FACTOR_SECRET))->forSecondFactor(7);

    // Five attempts running at the same time: counted, none of them has locked yet.
    foreach (range(1, 5) as $attempt) {
        $this->attempts->recordFailure($subject, $this->clock->now(), $this->clock->now() + 86400);
    }

    expect($this->verify->verify(7, currentCode($this->secret, $this->clock)))->toBe(SecondFactorOutcome::LockedOut)
        ->and($this->factors->lastTotpStep(7))->toBe(intdiv($this->clock->now(), 30) - 1);
});

it('forgets the wrong codes once the right one is typed', function (): void {
    $this->activate->activate(7, $this->secret, currentCode($this->secret, $this->clock, -1));

    foreach (range(1, 4) as $attempt) {
        $this->verify->verify(7, wrongCode($this->secret, $this->clock));
    }

    $this->verify->verify(7, currentCode($this->secret, $this->clock));

    foreach (range(1, 5) as $attempt) {
        expect($this->verify->verify(7, wrongCode($this->secret, $this->clock)))->toBe(SecondFactorOutcome::Rejected);
    }
});

it('issues ten distinct recovery codes and keeps none in clear', function (): void {
    $codes = $this->issue->generate(7);

    expect($codes)->toHaveCount(10)
        ->and(array_unique($codes))->toHaveCount(10)
        ->and($codes[0])->toMatch('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/D')
        ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10)
        ->and($this->factors->recoveryCodeHashes(7))->not->toContain(RecoveryCode::normalise($codes[0]));
});

it('accepts each recovery code once, even when the authenticator key cannot be read', function (): void {
    $codes = $this->issue->generate(7);
    $this->factors->saveTotp(7, 'v1:from-another-installation', 1);

    expect($this->verify->verify(7, strtolower($codes[3])))->toBe(SecondFactorOutcome::Passed)
        ->and($this->verify->verify(7, $codes[3]))->toBe(SecondFactorOutcome::Rejected)
        ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(9);
});

it('takes over a backup code of the Two-Factor plugin as it is', function (): void {
    $this->factors->replaceRecoveryCodes(7, [wp_hash_password('48151623')]);

    expect($this->verify->verify(7, '4815 1623'))->toBe(SecondFactorOutcome::Passed);
});

it('does not let anybody through when the key cannot be read', function (): void {
    $this->factors->saveTotp(7, 'v1:from-another-installation', 1);

    expect(fn () => $this->verify->verify(7, '123456'))->toThrow(UndecryptableSecretException::class);
});

it('does not let anybody through when the counters cannot be reached', function (): void {
    $verify = new VerifySecondFactor($this->factors, $this->cipher, new WordPressRecoveryCodeHasher, new ExplodingAttemptStore, new DeriveSubjects(FACTOR_SECRET), $this->clock, $this->events, new EmailCodes($this->factors, new WordPressRecoveryCodeHasher, $this->mailbox, $this->clock), new FilteredSecondFactorMethods(new WordPressHookRegistrar));

    expect(fn () => $verify->verify(7, '123456'))->toThrow(RuntimeException::class);
});

it('rejects a well-formed recovery code that is not one of the set', function (): void {
    $this->issue->generate(7);

    expect($this->verify->verify(7, 'ABCD-EFGH-JKLM-NPQR'))->toBe(SecondFactorOutcome::Rejected)
        ->and($this->factors->recoveryCodeHashes(7))->toHaveCount(10);
});

it('rejects what is neither a code nor a recovery code', function (): void {
    $this->issue->generate(7);

    expect($this->verify->verify(7, 'password'))->toBe(SecondFactorOutcome::Rejected);
});

it('keeps the counter of the codes out of reach of the login form', function (): void {
    $subjects = new DeriveSubjects(FACTOR_SECRET);
    $codes = $subjects->forSecondFactor(7);

    foreach (['7', 'second_factor', "second_factor\x007"] as $typed) {
        expect($codes->equals($subjects->forAccount($typed)))->toBeFalse();
    }
});

it('tells when a recovery code is used, with how many are left', function (): void {
    $this->activate->activate(7, $this->secret, currentCode($this->secret, $this->clock));
    $codes = $this->issue->generate(7);

    $this->verify->verify(7, $codes[0]);

    expect($this->events->heard)->toBe([['recoveryCodeUsed', 7, 9]]);
});

it('tells when wrong codes put the account on hold, once', function (): void {
    $this->activate->activate(7, $this->secret, currentCode($this->secret, $this->clock));

    foreach (range(1, 7) as $attempt) {
        $this->verify->verify(7, wrongCode($this->secret, $this->clock));
    }

    expect($this->events->heard)->toBe([['lockedOut', 7, $this->clock->now() + 900, false]]);
});

it('tells when a second factor is removed, and only when there was one', function (bool $byOperator): void {
    $remove = new RemoveSecondFactor($this->factors, $this->events, new FilteredSecondFactorMethods(new WordPressHookRegistrar));
    $this->factors->saveCandidate(7, 'v1:half-done');

    $remove->remove(7, $byOperator);

    expect($this->factors->candidate(7))->toBeNull()
        ->and($this->events->heard)->toBe([]);

    $this->factors->saveTotp(7, 'v1:sealed', 1);
    $remove->remove(7, $byOperator);

    expect($this->factors->totpSecret(7))->toBeNull()
        ->and($this->events->heard)->toBe([['disabled', 7, $byOperator]]);
})->with([[true], [false]]);

it('tells when the recovery codes are renewed', function (): void {
    $codes = (new RenewRecoveryCodes($this->issue, $this->events))->renew(7);

    expect($codes)->toHaveCount(10)
        ->and($this->events->heard)->toBe([['recoveryCodesRenewed', 7]]);
});

it('tells once that the factor is on, and not as renewed codes', function (): void {
    $enrol = new EnrolAuthenticator($this->factors, $this->cipher, $this->activate, $this->issue, $this->events);
    $secret = $enrol->key(7, 'flow');

    $enrol->confirm(7, wrongCode($secret, $this->clock), 'flow');

    expect($this->events->heard)->toBe([]);

    $enrol->confirm(7, currentCode($secret, $this->clock), 'flow');

    expect($this->events->heard)->toBe([['enabled', 7]]);
});
