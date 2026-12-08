<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Port\Out\SecretCipherPort;
use SensitiveParameter;
use SodiumException;

/**
 * XChaCha20-Poly1305, under a key derived from `PORTCULLIS_SECRET` or, without
 * it, from the WordPress keys.
 *
 * A database alone therefore reveals no authenticator key. The stored form
 * carries a version, so that the scheme can change without losing enrollments.
 */
final class SodiumSecretCipher implements SecretCipherPort
{
    private const string VERSION = 'v1:';

    private const string CONTEXT = 'portcullis-second-factor';

    private const array WORDPRESS_KEYS = ['AUTH_KEY', 'AUTH_SALT', 'SECURE_AUTH_KEY', 'SECURE_AUTH_SALT'];

    /**
     * @param  string|null  $secret  Key material, `null` when there is nothing secret to derive from.
     */
    public function __construct(#[SensitiveParameter] private readonly ?string $secret) {}

    /**
     * The cipher of this installation.
     *
     * Without any configured secret there is no cipher rather than one keyed by a
     * value anybody can compute.
     */
    public static function fromEnvironment(EnvironmentReader $reader = new EnvironmentReader): self
    {
        return new self($reader->string(EnvironmentThrottleSettings::SECRET) ?? self::keyFromWordPress($reader));
    }

    /**
     * Key material derived from the keys of WordPress, wherever they are set,
     * `null` when there is nothing secret among them.
     */
    public static function keyFromWordPress(EnvironmentReader $reader = new EnvironmentReader): ?string
    {
        $material = '';

        foreach (self::WORDPRESS_KEYS as $key) {
            // Untrimmed: the value as WordPress uses it.
            $value = $reader->raw($key);
            // The placeholder of wp-config-sample.php is known to everybody.
            $material .= is_string($value) && $value !== 'put your unique phrase here' ? $value : '';
        }

        return $material === '' ? null : hash('sha256', 'portcullis-subjects|'.$material);
    }

    public function seal(#[SensitiveParameter] string $plain, int $userId): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, (string) $userId, $nonce, $this->key());

        return self::VERSION.base64_encode($nonce.$cipher);
    }

    public function open(string $sealed, int $userId): string
    {
        $key = $this->key();
        $decoded = str_starts_with($sealed, self::VERSION) ? base64_decode(substr($sealed, strlen(self::VERSION)), true) : false;

        if ($decoded === false) {
            throw UndecryptableSecretException::create();
        }

        try {
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($decoded, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
                (string) $userId,
                substr($decoded, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
                $key,
            );
        } catch (SodiumException) {
            throw UndecryptableSecretException::create();
        }

        if ($plain === false) {
            throw UndecryptableSecretException::create();
        }

        return $plain;
    }

    private function key(): string
    {
        if ($this->secret === null || strlen($this->secret) < DeriveSubjects::MINIMUM_SECRET_LENGTH) {
            throw MissingEncryptionKeyException::create();
        }

        return hash_hkdf('sha256', $this->secret, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::CONTEXT);
    }
}
