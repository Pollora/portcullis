<?php

declare(strict_types=1);

use Pollora\Portcullis\Port\Out\AnonymousChallengeStorePort;

/**
 * What every store of anonymous challenges must do.
 *
 * @param  Closure(): AnonymousChallengeStorePort  $store
 */
function anonymousChallengeStoreContract(Closure $store): void
{
    it('gives a challenge back to one taker only, exactly as it was kept', function () use ($store): void {
        $subject = $store();
        $subject->save('contract-key', '17:a"b\\c', 600);

        expect($subject->take('another-key'))->toBeNull()
            ->and($subject->take('contract-key'))->toBe('17:a"b\\c')
            ->and($subject->take('contract-key'))->toBeNull();
    });

    it('keeps a challenge under each key apart', function () use ($store): void {
        $subject = $store();
        $subject->save('contract-one', 'one', 600);
        $subject->save('contract-two', 'two', 600);

        expect($subject->take('contract-two'))->toBe('two')
            ->and($subject->take('contract-one'))->toBe('one');
    });
}
