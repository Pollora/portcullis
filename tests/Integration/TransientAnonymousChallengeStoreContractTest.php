<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\TransientAnonymousChallengeStore;

require_once __DIR__.'/../Contract/AnonymousChallengeStoreContract.php';

if (! is_string(getenv('PORTCULLIS_WP_LOAD')) || getenv('PORTCULLIS_WP_LOAD') === '') {
    return;
}

require_once __DIR__.'/bootstrap.php';

anonymousChallengeStoreContract(fn (): TransientAnonymousChallengeStore => new TransientAnonymousChallengeStore);
