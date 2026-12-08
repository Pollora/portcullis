<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;

const CIPHER_SECRET = 'a-secret-long-enough-to-encrypt-keys-with';

it('encrypts differently every time and reads both back', function (): void {
    $cipher = new SodiumSecretCipher(CIPHER_SECRET);
    $first = $cipher->seal('KEY', 7);
    $second = $cipher->seal('KEY', 7);

    expect($first)->not->toBe($second)
        ->and($first)->toStartWith('v1:')
        ->and($first)->not->toContain('KEY')
        ->and($cipher->open($first, 7))->toBe('KEY')
        ->and($cipher->open($second, 7))->toBe('KEY');
});

it('does not open a value it should not', function (Closure $alter, int $userId, string $secret): void {
    $sealed = (new SodiumSecretCipher(CIPHER_SECRET))->seal('KEY', 7);

    expect(fn () => (new SodiumSecretCipher($secret))->open($alter($sealed), $userId))->toThrow(UndecryptableSecretException::class);
})->with([
    'copied to another account' => [fn (string $v): string => $v, 8, CIPHER_SECRET],
    'under other keys' => [fn (string $v): string => $v, 7, str_repeat('b', 32)],
    'tampered with' => [fn (string $v): string => substr($v, 0, -4).(str_ends_with($v, 'AAA=') ? 'BBB=' : 'AAA='), 7, CIPHER_SECRET],
    'truncated' => [fn (string $v): string => substr($v, 0, 10), 7, CIPHER_SECRET],
    'of another version' => [fn (string $v): string => 'v2:'.substr($v, 3), 7, CIPHER_SECRET],
    'not base64' => [fn (string $v): string => 'v1:***', 7, CIPHER_SECRET],
]);

it('refuses to work without a secret worth the name', function (?string $secret): void {
    expect(fn () => (new SodiumSecretCipher($secret))->seal('KEY', 7))->toThrow(MissingEncryptionKeyException::class)
        ->and(fn () => (new SodiumSecretCipher($secret))->open('v1:AAAA', 7))->toThrow(MissingEncryptionKeyException::class);
})->with([[null], [''], [str_repeat('a', 31)]]);

it('accepts a secret of exactly 32 bytes', function (): void {
    $cipher = new SodiumSecretCipher(str_repeat('a', 32));

    expect($cipher->open($cipher->seal('KEY', 1), 1))->toBe('KEY');
});

it('reads the configured secret, then the WordPress keys, and nothing else', function (): void {
    $code = <<<'PHP'
        $cipher = fn () => Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher::fromEnvironment();
        try { $cipher()->seal('KEY', 1); echo 'sealed '; } catch (Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException) { echo 'no key '; }
        define('AUTH_KEY', 'an auth key');
        $sealed = $cipher()->seal('KEY', 1);
        echo $cipher()->open($sealed, 1), ' ';
        define('PORTCULLIS_SECRET', str_repeat('s', 32));
        try { $cipher()->open($sealed, 1); echo 'same'; } catch (Pollora\Portcullis\Domain\Exception\UndecryptableSecretException) { echo 'other'; }
        PHP;

    expect(runInSubprocess($code)['stdout'])->toBe('no key KEY other');
});

it('takes the configured secret from the environment', function (): void {
    $_ENV['PORTCULLIS_SECRET'] = CIPHER_SECRET;

    try {
        $sealed = SodiumSecretCipher::fromEnvironment()->seal('KEY', 1);
    } finally {
        unset($_ENV['PORTCULLIS_SECRET']);
    }

    expect((new SodiumSecretCipher(CIPHER_SECRET))->open($sealed, 1))->toBe('KEY');
});

it('falls back to the WordPress keys, wherever they are set', function (): void {
    $code = <<<'PHP'
        $_ENV['AUTH_KEY'] = 'an auth key';
        $cipher = Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher::fromEnvironment();
        $expected = new Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher(hash('sha256', 'portcullis-subjects|an auth key'));
        echo $expected->open($cipher->seal('KEY', 1), 1);
        PHP;

    expect(runInSubprocess($code)['stdout'])->toBe('KEY');
});

it('derives nothing from keys everybody knows', function (string $value): void {
    $code = '$_ENV["AUTH_KEY"] = '.var_export($value, true).'; $_ENV["SECURE_AUTH_SALT"] = '.var_export($value, true).';'
        .'var_export(Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher::keyFromWordPress());';

    expect(runInSubprocess($code)['stdout'])->toBe('NULL');
})->with(['put your unique phrase here', '   ']);

it('gives the attempt counters a secret from keys set only in the environment', function (): void {
    $code = <<<'PHP'
        $_ENV['AUTH_KEY'] = 'an auth key';
        echo Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentThrottleSettings::derivedSecret();
        PHP;

    expect(runInSubprocess($code)['stdout'])->toBe(hash('sha256', 'portcullis-subjects|an auth key'));
});
