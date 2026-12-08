<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\TransientPendingLoginStore;
use Pollora\Portcullis\Tests\Support\InMemoryPendingLoginStore;
use Pollora\Portcullis\Tests\Support\Wp;

require_once __DIR__.'/../../Contract/PendingLoginStoreContract.php';

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

describe('in memory', function (): void {
    pendingLoginStoreContract(fn (): InMemoryPendingLoginStore => new InMemoryPendingLoginStore);
});

describe('transients', function (): void {
    pendingLoginStoreContract(fn (): TransientPendingLoginStore => new TransientPendingLoginStore);

    it('keeps nothing it cannot trust', function (string $field): void {
        $data = ['user' => 7, 'remember' => false, 'redirect' => '', 'interim' => false, 'fingerprint' => 'f', 'expires' => 1, 'enrolled' => false];
        $store = new TransientPendingLoginStore;

        set_site_transient('portcullis_login_key', $data, 600);
        expect($store->find('key'))->not->toBeNull();

        $data[$field] = null;
        set_site_transient('portcullis_login_key', $data, 600);
        expect($store->find('key'))->toBeNull()
            ->and(array_keys(Wp::$transients))->toBe(['portcullis_login_key']);
    })->with([['user'], ['remember'], ['redirect'], ['interim'], ['fingerprint'], ['expires'], ['enrolled']]);
});
