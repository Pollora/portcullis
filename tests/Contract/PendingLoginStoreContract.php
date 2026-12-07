<?php

declare(strict_types=1);

use Pollora\Portcullis\Domain\Model\PendingLogin;
use Pollora\Portcullis\Port\Out\PendingLoginStorePort;

/**
 * What every pending sign-on store must do.
 *
 * @param  Closure(): PendingLoginStorePort  $store
 */
function pendingLoginStoreContract(Closure $store): void
{
    it('gives back a pending sign-on exactly as it was kept', function () use ($store): void {
        $kept = new PendingLogin(7, true, 'https://example.test/account/', true, 'fingerprint', 1_900_000_000, true);
        $subject = $store();
        $subject->save('contract-key', $kept, 600);

        expect($subject->find('contract-key'))->toEqual($kept)
            ->and($subject->find('another-key'))->toBeNull();

        $subject->delete('contract-key');
    });

    it('lets one caller only remove a pending sign-on', function () use ($store): void {
        $subject = $store();
        $subject->save('contract-key', new PendingLogin(7, false, '', false, 'fingerprint', 1_900_000_000), 600);

        expect($subject->delete('contract-key'))->toBeTrue()
            ->and($subject->delete('contract-key'))->toBeFalse()
            ->and($subject->find('contract-key'))->toBeNull();
    });
}
