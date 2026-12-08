<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\UserMeta;

require_once __DIR__.'/../../Contract/SecondFactorStoreContract.php';

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

dataset('second factor stores', [
    'in memory' => [fn (): array => [new InMemorySecondFactorStore, 1, 2]],
    'user meta' => [fn (): array => [new UserMetaSecondFactorStore, 1, 2]],
]);

secondFactorStoreContract('second factor stores');

it('refuses a period another request used while this one was running', function (): void {
    $store = new UserMetaSecondFactorStore;
    $store->saveTotp(1, 'v1:sealed', 100);

    UserMeta::$beforeUpdate = static function (): void {
        UserMeta::$rows[1][UserMetaSecondFactorStore::LAST_STEP] = ['101'];
    };

    expect($store->advanceTotpStep(1, 101))->toBeFalse();
});

it('does not overwrite a period of 0, whose condition WordPress would ignore', function (): void {
    $store = new UserMetaSecondFactorStore;
    $store->saveTotp(1, 'v1:sealed', 0);

    expect($store->advanceTotpStep(1, 5))->toBeFalse()
        ->and($store->lastTotpStep(1))->toBe(0);
});
