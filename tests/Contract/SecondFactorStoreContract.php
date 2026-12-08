<?php

declare(strict_types=1);

/*
 * The behaviour every SecondFactorStorePort implementation must reproduce.
 *
 * @param  string  $dataset  Name of a dataset yielding `Closure(): array{SecondFactorStorePort, int, int}`:
 *                           a store and the IDs of two accounts.
 */
function secondFactorStoreContract(string $dataset): void
{
    it('knows nothing of an account that set nothing up', function (Closure $make): void {
        [$store, $user] = $make();

        expect($store->totpSecret($user))->toBeNull()
            ->and($store->lastTotpStep($user))->toBe(0)
            ->and($store->recoveryCodeHashes($user))->toBe([])
            ->and($store->advanceTotpStep($user, 10))->toBeFalse()
            ->and($store->consumeRecoveryCode($user, 'nothing'))->toBeFalse();
    })->with($dataset);

    it('keeps the authenticator of each account apart', function (Closure $make): void {
        [$store, $user, $other] = $make();

        $store->saveTotp($user, 'v1:sealed', 100);

        expect($store->totpSecret($user))->toBe('v1:sealed')
            ->and($store->lastTotpStep($user))->toBe(100)
            ->and($store->totpSecret($other))->toBeNull();
    })->with($dataset);

    it('only moves the last used period forward', function (Closure $make): void {
        [$store, $user] = $make();
        $store->saveTotp($user, 'v1:sealed', 100);

        expect($store->advanceTotpStep($user, 101))->toBeTrue()
            ->and($store->advanceTotpStep($user, 101))->toBeFalse()
            ->and($store->advanceTotpStep($user, 99))->toBeFalse()
            ->and($store->lastTotpStep($user))->toBe(101);
    })->with($dataset);

    it('uses a recovery code up once, hashes with dollars and slashes included', function (Closure $make): void {
        [$store, $user] = $make();
        $store->replaceRecoveryCodes($user, ['$wp$2y$10$ab\\cd', '$2y$04$other']);

        expect($store->recoveryCodeHashes($user))->toBe(['$wp$2y$10$ab\\cd', '$2y$04$other'])
            ->and($store->consumeRecoveryCode($user, '$wp$2y$10$ab\\cd'))->toBeTrue()
            ->and($store->consumeRecoveryCode($user, '$wp$2y$10$ab\\cd'))->toBeFalse()
            ->and($store->recoveryCodeHashes($user))->toBe(['$2y$04$other']);
    })->with($dataset);

    it('replaces the whole set of recovery codes', function (Closure $make): void {
        [$store, $user] = $make();
        $store->replaceRecoveryCodes($user, ['old']);
        $store->replaceRecoveryCodes($user, ['new']);

        expect($store->recoveryCodeHashes($user))->toBe(['new']);
    })->with($dataset);

    it('forgets one account and leaves the others', function (Closure $make): void {
        [$store, $user, $other] = $make();

        foreach ([$user, $other] as $id) {
            $store->saveTotp($id, 'v1:sealed', 100);
            $store->replaceRecoveryCodes($id, ['code']);
        }

        $store->forget($user);

        expect($store->totpSecret($user))->toBeNull()
            ->and($store->lastTotpStep($user))->toBe(0)
            ->and($store->recoveryCodeHashes($user))->toBe([])
            ->and($store->totpSecret($other))->toBe('v1:sealed')
            ->and($store->recoveryCodeHashes($other))->toBe(['code']);
    })->with($dataset);

    it('keeps the key being set up apart from the proven one', function (Closure $make): void {
        [$store, $user, $other] = $make();

        $store->saveCandidate($user, 'v1:first');
        $store->saveCandidate($user, 'v1:second');

        expect($store->candidate($user))->toBe('v1:second')
            ->and($store->candidate($other))->toBeNull()
            ->and($store->totpSecret($user))->toBeNull();

        $store->dropCandidate($user);

        expect($store->candidate($user))->toBeNull();
    })->with($dataset);

    it('remembers when an account was first asked, until it is forgotten', function (Closure $make): void {
        [$store, $user, $other] = $make();

        expect($store->graceStartedAt($user))->toBeNull();

        $store->startGrace($user, 1_700_000_000);
        $store->saveCandidate($user, 'v1:sealed');

        expect($store->graceStartedAt($user))->toBe(1_700_000_000)
            ->and($store->graceStartedAt($other))->toBeNull();

        $store->forget($user);

        expect($store->graceStartedAt($user))->toBeNull()->and($store->candidate($user))->toBeNull();
    })->with($dataset);

    it('counts an account as protected by either kind of factor', function (Closure $make): void {
        [$store, $user, $other] = $make();

        expect($store->hasSecondFactor($user))->toBeFalse();

        $store->enableEmail($user);

        expect($store->hasSecondFactor($user))->toBeTrue()
            ->and($store->usesEmail($user))->toBeTrue()
            ->and($store->hasSecondFactor($other))->toBeFalse()
            ->and($store->usesEmail($other))->toBeFalse();

        $store->saveTotp($user, 'v1:sealed', 100);

        expect($store->hasSecondFactor($user))->toBeTrue()
            ->and($store->usesEmail($user))->toBeFalse();
    })->with($dataset);

    it('keeps the added method of an account in place of any other factor', function (Closure $make): void {
        [$store, $user, $other] = $make();
        $store->saveTotp($user, 'v1:sealed', 100);

        expect($store->method($user))->toBeNull();

        $store->enableMethod($user, 'sms');

        expect($store->method($user))->toBe('sms')
            ->and($store->hasSecondFactor($user))->toBeTrue()
            ->and($store->totpSecret($user))->toBeNull()
            ->and($store->lastTotpStep($user))->toBe(0)
            ->and($store->method($other))->toBeNull();

        $store->enableEmail($user);

        expect($store->method($user))->toBeNull()->and($store->usesEmail($user))->toBeTrue();

        $store->saveEmailCode($user, 'hash', [100]);
        $store->enableMethod($user, 'sms');

        expect($store->usesEmail($user))->toBeFalse()->and($store->emailCodeHash($user))->toBeNull();

        $store->saveTotp($user, 'v1:sealed', 100);

        expect($store->method($user))->toBeNull();

        $store->enableMethod($user, 'sms');
        $store->forget($user);

        expect($store->method($user))->toBeNull()->and($store->hasSecondFactor($user))->toBeFalse();
    })->with($dataset);

    it('keeps one emailed code, used up once, with when codes were sent', function (Closure $make): void {
        [$store, $user, $other] = $make();

        expect($store->emailCodeHash($user))->toBeNull()
            ->and($store->emailCodeSends($user))->toBe([])
            ->and($store->consumeEmailCode($user, 'nothing'))->toBeFalse();

        $store->saveEmailCode($user, 'first\\hash', [100]);
        $store->saveEmailCode($user, 'second\\hash', [100, 200]);

        expect($store->emailCodeHash($user))->toBe('second\\hash')
            ->and($store->emailCodeSends($user))->toBe([100, 200])
            ->and($store->emailCodeHash($other))->toBeNull()
            ->and($store->consumeEmailCode($user, 'first\\hash'))->toBeFalse()
            ->and($store->consumeEmailCode($user, 'second\\hash'))->toBeTrue()
            ->and($store->consumeEmailCode($user, 'second\\hash'))->toBeFalse()
            ->and($store->emailCodeHash($user))->toBeNull()
            // Kept: what limits the sending outlives the code.
            ->and($store->emailCodeSends($user))->toBe([100, 200]);
    })->with($dataset);

    it('drops the emailed code when an app takes over, and everything when forgetting', function (Closure $make): void {
        [$store, $user] = $make();
        $store->enableEmail($user);
        $store->saveEmailCode($user, 'hash', [100]);
        $store->saveTotp($user, 'v1:sealed', 100);

        expect($store->emailCodeHash($user))->toBeNull();

        $store->enableEmail($user);
        $store->saveEmailCode($user, 'hash', [100]);
        $store->forget($user);

        expect($store->hasSecondFactor($user))->toBeFalse()
            ->and($store->usesEmail($user))->toBeFalse()
            ->and($store->emailCodeHash($user))->toBeNull()
            ->and($store->emailCodeSends($user))->toBe([]);
    })->with($dataset);

    it('keeps the trusted browsers with the password they were trusted under', function (Closure $make): void {
        [$store, $user, $other] = $make();

        expect($store->trustedBrowsers($user))->toBe([])->and($store->trustedPassword($user))->toBe('');

        $store->saveTrustedBrowsers($user, ['aa' => 100, 'bb' => 200], 'print');

        expect($store->trustedBrowsers($user))->toBe(['aa' => 100, 'bb' => 200])
            ->and($store->trustedPassword($user))->toBe('print')
            ->and($store->trustedBrowsers($other))->toBe([]);

        $store->forgetTrustedBrowsers($user);

        expect($store->trustedBrowsers($user))->toBe([])->and($store->trustedPassword($user))->toBe('');
    })->with($dataset);

    it('forgets the trusted browsers with a new second factor', function (Closure $make): void {
        [$store, $user] = $make();

        foreach ([
            fn () => $store->saveTotp($user, 'v1:sealed', 1),
            fn () => $store->enableEmail($user),
            fn () => $store->enableMethod($user, 'sms'),
            fn () => $store->forget($user),
        ] as $change) {
            $store->saveTrustedBrowsers($user, ['aa' => 100], 'print');
            $change();

            expect($store->trustedBrowsers($user))->toBe([]);
        }
    })->with($dataset);
}
