<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;

require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/../Contract/SecondFactorStoreContract.php';

if (! defined('ABSPATH')) {
    it('needs a WordPress installation')->skip('Set PORTCULLIS_WP_LOAD to run the integration suite.');

    return;
}

dataset('real second factor stores', [
    'user meta' => [function (): array {
        $users = array_map(static function (): int {
            $id = wp_insert_user(['user_login' => 'portcullis-'.bin2hex(random_bytes(6)), 'user_pass' => wp_generate_password()]);

            return is_int($id) ? $id : throw new RuntimeException('Could not create a test user.');
        }, [1, 2]);

        return [new UserMetaSecondFactorStore, ...$users];
    }],
]);

secondFactorStoreContract('real second factor stores');

it('verifies a recovery code with the hasher of WordPress', function (): void {
    $hasher = new WordPressRecoveryCodeHasher;
    $hash = $hasher->hash('ABCDEFGHJKLMNPQR');

    expect($hasher->verify('ABCDEFGHJKLMNPQR', $hash))->toBeTrue()
        ->and($hasher->verify('ABCDEFGHJKLMNPQS', $hash))->toBeFalse();
});
