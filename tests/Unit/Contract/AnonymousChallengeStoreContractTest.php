<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\TransientAnonymousChallengeStore;
use Pollora\Portcullis\Tests\Support\InMemoryAnonymousChallengeStore;

require_once __DIR__.'/../../Contract/AnonymousChallengeStoreContract.php';

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

describe('in memory', function (): void {
    anonymousChallengeStoreContract(fn (): InMemoryAnonymousChallengeStore => new InMemoryAnonymousChallengeStore);
});

describe('transients', function (): void {
    anonymousChallengeStoreContract(fn (): TransientAnonymousChallengeStore => new TransientAnonymousChallengeStore);
});
