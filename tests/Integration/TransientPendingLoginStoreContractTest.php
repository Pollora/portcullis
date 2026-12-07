<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\TransientPendingLoginStore;

require_once __DIR__.'/../Contract/PendingLoginStoreContract.php';

if (! is_string(getenv('PORTCULLIS_WP_LOAD')) || getenv('PORTCULLIS_WP_LOAD') === '') {
    return;
}

require_once __DIR__.'/bootstrap.php';

pendingLoginStoreContract(fn (): TransientPendingLoginStore => new TransientPendingLoginStore);
