<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use OpenSSLAsymmetricKey;
use Pollora\Portcullis\Domain\Model\Passkey;
use RuntimeException;
use stdClass;

/**
 * An authenticator in software: an ES256 key pair, answering as a browser would
 * hand the answers over, so that the real checks run on real signatures.
 */
final class SoftwareAuthenticator
{
    public int $counter = 0;

    /** Whether it says the person was verified. */
    public bool $verifies = true;

    /**
     * Whether answers carry everything `PublicKeyCredential.toJSON()` adds in
     * browsers, rather than the fields the check needs.
     */
    public bool $likeBrowsers = false;

    public readonly string $id;

    private readonly OpenSSLAsymmetricKey $key;

    public function __construct(public string $origin = 'https://example.com')
    {
        $this->id = random_bytes(16);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->key = $key instanceof OpenSSLAsymmetricKey ? $key : throw new RuntimeException('No EC key.');
    }

    /**
     * Bytes in the shorter coordinate of the key as OpenSSL gives it, before padding.
     */
    public function shortestCoordinate(): int
    {
        $details = openssl_pkey_get_details($this->key);
        $ec = is_array($details) && is_array($details['ec'] ?? null) ? $details['ec'] : [];

        return min(strlen(is_string($ec['x'] ?? null) ? $ec['x'] : ''), strlen(is_string($ec['y'] ?? null) ? $ec['y'] : ''));
    }

    /**
     * The JSON a browser posts after `navigator.credentials.create()`.
     */
    public function create(string $challenge, string $rpId): string
    {
        $details = openssl_pkey_get_details($this->key);
        $ec = is_array($details) && is_array($details['ec'] ?? null) ? $details['ec'] : [];
        $x = $ec['x'] ?? null;
        $y = $ec['y'] ?? null;
        // OpenSSL drops the leading zero bytes of a coordinate; COSE wants all 32.
        $cose = self::cbor([1 => 2, 3 => -7, -1 => 1, -2 => self::bytes(self::coordinate($x)), -3 => self::bytes(self::coordinate($y))]);
        $authData = hash('sha256', $rpId, true).chr($this->flags() | 0x40).pack('N', $this->counter)
            .str_repeat("\0", 16).pack('n', strlen($this->id)).$this->id.$cose;

        $pem = is_array($details) && is_string($details['key'] ?? null) ? $details['key'] : '';

        return $this->credential([
            'clientDataJSON' => Passkey::encode($this->clientData('webauthn.create', $challenge)),
            'attestationObject' => Passkey::encode(self::cbor(['fmt' => 'none', 'attStmt' => [], 'authData' => self::bytes($authData)])),
            'transports' => ['internal'],
        ] + ($this->likeBrowsers ? [
            'authenticatorData' => Passkey::encode($authData),
            'publicKey' => Passkey::encode((string) base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $pem) ?? '', true)),
            'publicKeyAlgorithm' => -7,
        ] : []));
    }

    /**
     * The JSON a browser posts after `navigator.credentials.get()`.
     */
    public function get(string $challenge, string $rpId, string $userHandle): string
    {
        $this->counter++;
        $clientData = $this->clientData('webauthn.get', $challenge);
        $authData = hash('sha256', $rpId, true).chr($this->flags()).pack('N', $this->counter);
        openssl_sign($authData.hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => Passkey::encode($clientData),
            'authenticatorData' => Passkey::encode($authData),
            'signature' => Passkey::encode(is_string($signature) ? $signature : ''),
            'userHandle' => Passkey::encode($userHandle),
        ]);
    }

    private function flags(): int
    {
        return 0x01 | ($this->verifies ? 0x04 : 0);
    }

    private function clientData(string $type, string $challenge): string
    {
        return (string) json_encode(['type' => $type, 'challenge' => Passkey::encode($challenge), 'origin' => $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function credential(array $response): string
    {
        $credential = ['id' => Passkey::encode($this->id), 'rawId' => Passkey::encode($this->id), 'type' => 'public-key', 'response' => $response];

        if ($this->likeBrowsers) {
            $credential += ['authenticatorAttachment' => 'platform', 'clientExtensionResults' => new stdClass];
        }

        return (string) json_encode($credential, JSON_UNESCAPED_SLASHES);
    }

    /**
     * A byte string for {@see self::cbor()}, told apart from text.
     */
    private static function coordinate(mixed $value): string
    {
        return str_pad(is_string($value) ? $value : '', 32, "\0", STR_PAD_LEFT);
    }

    private static function bytes(string $bytes): object
    {
        return (object) ['bytes' => $bytes];
    }

    /**
     * The little of CBOR an attestation needs: integers, text, bytes and maps.
     */
    private static function cbor(mixed $value): string
    {
        return match (true) {
            is_int($value) => $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value),
            is_string($value) => self::head(3, strlen($value)).$value,
            is_object($value) && isset($value->bytes) && is_string($value->bytes) => self::head(2, strlen($value->bytes)).$value->bytes,
            is_array($value) => self::head(5, count($value)).implode('', array_map(static fn (int|string $key, mixed $item): string => self::cbor($key).self::cbor($item), array_keys($value), $value)),
            default => throw new RuntimeException('Not encodable.'),
        };
    }

    private static function head(int $major, int $length): string
    {
        return match (true) {
            $length < 24 => chr($major << 5 | $length),
            $length < 256 => chr($major << 5 | 24).chr($length),
            default => chr($major << 5 | 25).pack('n', $length),
        };
    }
}
