<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\KeyedCodeHasher;

it('recognises the code it hashed, and no other', function (): void {
    $hasher = new KeyedCodeHasher('a-secret-of-the-installation');
    $hash = $hasher->hash('042517');

    expect($hasher->verify('042517', $hash))->toBeTrue()
        ->and($hasher->verify('042518', $hash))->toBeFalse()
        ->and($hasher->verify('042517', ''))->toBeFalse();
});

it('cannot be recomputed without the key of the installation', function (): void {
    $hash = (new KeyedCodeHasher('a-secret-of-the-installation'))->hash('042517');

    expect($hash)->toBe(hash_hmac('sha256', '042517', hash_hmac('sha256', 'portcullis-email-code', 'a-secret-of-the-installation')))
        ->and((new KeyedCodeHasher('the-secret-of-another-one'))->verify('042517', $hash))->toBeFalse();
});
