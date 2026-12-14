<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\UserMeta;

require_once __DIR__.'/../../Contract/SecondFactorStoreContract.php';
require_once __DIR__.'/../../Contract/PasskeyStoreContract.php';

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

dataset('second factor stores', [
    'in memory' => [fn (): array => [new InMemorySecondFactorStore, 1, 2]],
    'user meta' => [fn (): array => [new UserMetaSecondFactorStore, 1, 2]],
]);

secondFactorStoreContract('second factor stores');
passkeyStoreContract('second factor stores');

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

it('skips a passkey row it cannot read', function (mixed $row): void {
    UserMeta::$rows[1][UserMetaSecondFactorStore::PASSKEY] = [$row, '{"id":"aWQ","key":"a2V5","counter":0,"rp":"example.com","name":"Key","created":1,"used":null,"transports":["usb",3],"aaguid":""}'];
    $store = new UserMetaSecondFactorStore;

    expect(array_column($store->passkeys(1), 'name'))->toBe(['Key'])
        ->and($store->passkeys(1)[0]->transports)->toBe(['usb']);
})->with([
    'not JSON' => ['nope'],
    'not text' => [['id' => 'x']],
    'no identifier' => ['{"key":"a2V5","counter":0,"rp":"x","name":"x","created":1}'],
    'an empty identifier' => ['{"id":"","key":"a2V5","counter":0,"rp":"x","name":"x","created":1}'],
    'an identifier that is not base64url' => ['{"id":"a+b","key":"a2V5","counter":0,"rp":"x","name":"x","created":1}'],
    'no key' => ['{"id":"eA","key":"","counter":0,"rp":"x","name":"x","created":1}'],
    'a counter in text' => ['{"id":"eA","key":"a2V5","counter":"0","rp":"x","name":"x","created":1}'],
    'no domain' => ['{"id":"eA","key":"a2V5","counter":0,"name":"x","created":1}'],
    'no name' => ['{"id":"eA","key":"a2V5","counter":0,"rp":"x","created":1}'],
    'no date' => ['{"id":"eA","key":"a2V5","counter":0,"rp":"x","name":"x"}'],
    'transports that are not a list' => ['{"id":"eA","key":"a2V5","counter":0,"rp":"x","name":"x","created":1,"transports":"usb"}'],
]);

it('keeps the first of two handles made at the same time', function (): void {
    UserMeta::$rows[1][UserMetaSecondFactorStore::PASSKEY_USER] = ['short', Passkey::encode(str_repeat('a', 32)), Passkey::encode(str_repeat('b', 32))];

    expect((new UserMetaSecondFactorStore)->passkeyUserHandle(1))->toBe(str_repeat('a', 32));
});

it('does not replace a key another request changed meanwhile', function (): void {
    $store = new UserMetaSecondFactorStore;
    $key = new Passkey('id', 'key', 1, 'example.com', 'Key', 1);
    $store->addPasskey(1, $key);

    UserMeta::$beforeUpdate = static function (): void {
        UserMeta::$rows[1][UserMetaSecondFactorStore::PASSKEY] = ['changed'];
    };

    expect($store->replacePasskey(1, $key, $key->usedAt(2, 5)))->toBeFalse();
});

it('forgets the method that gives codes, and keeps the passkeys and the recovery codes', function (): void {
    $kept = [
        UserMetaSecondFactorStore::RECOVERY_CODE => ['hash'],
        UserMetaSecondFactorStore::PASSKEY => ['key'],
        UserMetaSecondFactorStore::PASSKEY_USER => ['handle'],
        UserMetaSecondFactorStore::GRACE => ['5'],
    ];
    $forgotten = [
        UserMetaSecondFactorStore::METHOD, UserMetaSecondFactorStore::EMAIL, UserMetaSecondFactorStore::EMAIL_CODE,
        UserMetaSecondFactorStore::EMAIL_SENDS, UserMetaSecondFactorStore::CANDIDATE, UserMetaSecondFactorStore::SECRET,
        UserMetaSecondFactorStore::LAST_STEP, UserMetaSecondFactorStore::TRUSTED,
    ];
    UserMeta::$rows[1] = $kept + array_fill_keys($forgotten, ['value']);
    UserMeta::$rows[2] = [UserMetaSecondFactorStore::SECRET => ['other']];

    (new UserMetaSecondFactorStore)->forgetCodeMethod(1);

    expect(UserMeta::$rows[1])->toBe($kept + array_fill_keys($forgotten, []))
        ->and(UserMeta::$rows[2])->toBe([UserMetaSecondFactorStore::SECRET => ['other']]);
});
