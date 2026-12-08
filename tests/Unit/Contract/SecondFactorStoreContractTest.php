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

it('locks the sending with a name of its own for each account, and releases that one', function (): void {
    $database = $GLOBALS['wpdb'] = new wpdb;
    $database->varResults = ['1', '1', '1'];
    $store = new UserMetaSecondFactorStore;

    expect($store->lockEmailSend(1))->toBeTrue();
    $store->unlockEmailSend(1);
    $store->lockEmailSend(2);

    [$taken, $released, $other] = $database->queries;

    expect($taken)->toMatch("/^SELECT GET_LOCK\\('portcullis_[0-9a-f]{32}', 0\\)$/D")
        ->and($released)->toBe(str_replace(['GET_LOCK', ', 0)'], ['RELEASE_LOCK', ')'], $taken))
        ->and($other)->not->toBe($taken)
        ->and(UserMeta::$cacheDropped)->toBe([[1, 'user_meta'], [2, 'user_meta']]);
});

it('stops a sending only when the database says another request holds the lock', function (?string $answer, bool $free): void {
    $database = $GLOBALS['wpdb'] = new wpdb;
    $database->varResults = [$answer];

    expect((new UserMetaSecondFactorStore)->lockEmailSend(1))->toBe($free);
})->with(['taken' => ['0', false], 'granted' => ['1', true], 'no named locks' => [null, true]]);

it('names the lock after the tables the accounts are in', function (): void {
    $database = $GLOBALS['wpdb'] = new wpdb;
    $store = new UserMetaSecondFactorStore;

    $store->lockEmailSend(1);
    $database->base_prefix = 'other_';
    $store->lockEmailSend(1);

    expect($database->queries[0])->not->toBe($database->queries[1]);
});

it('reads a trusted browser saved without a date as trusted long ago', function (): void {
    UserMeta::$rows[1][UserMetaSecondFactorStore::TRUSTED] = ['password,hash'];

    expect((new UserMetaSecondFactorStore)->trustedBrowsers(1))->toBe(['hash' => 0]);
});

it('knows no trusted browser from a value that is not text', function (mixed $stored): void {
    UserMeta::$rows[1][UserMetaSecondFactorStore::TRUSTED] = [$stored];
    $store = new UserMetaSecondFactorStore;

    expect($store->trustedPassword(1))->toBe('')
        ->and($store->trustedBrowsers(1))->toBe([]);
})->with(['empty' => [''], 'a list' => [['x']]]);

it('lists the recovery codes that are text, numbered from zero', function (): void {
    UserMeta::$rows[1][UserMetaSecondFactorStore::RECOVERY_CODE] = [['broken'], 'hash'];

    expect((new UserMetaSecondFactorStore)->recoveryCodeHashes(1))->toBe(['hash']);
});

it('advances from the first period, and not to the one already used', function (): void {
    $store = new UserMetaSecondFactorStore;
    $store->saveTotp(1, 'v1:sealed', 1);

    // WordPress reports no change for the same value: the guard must answer first.
    expect($store->advanceTotpStep(1, 1))->toBeFalse()
        ->and($store->advanceTotpStep(1, 2))->toBeTrue();
});

it('names the lock from the database, the prefix and the account', function (): void {
    $database = $GLOBALS['wpdb'] = new wpdb;
    $name = 'portcullis_'.md5((defined('DB_NAME') && is_string(DB_NAME) ? DB_NAME : '').'|wp_|7');

    (new UserMetaSecondFactorStore)->lockEmailSend(7);

    expect($database->queries)->toBe(["SELECT GET_LOCK('{$name}', 0)"]);
});
