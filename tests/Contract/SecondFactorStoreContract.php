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
}
