<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

use Pollora\Portcullis\Domain\Exception\InvalidTotpSecretException;

/**
 * The key shared with an authenticator app.
 *
 * Apps exchange it as base32 (RFC 4648), which is also how the Two-Factor plugin
 * stores it, so that an existing key can be taken over without a new scan.
 */
final class TotpSecret
{
    /**
     * Shortest key accepted: 128 bits, the minimum of RFC 4226.
     */
    public const int MINIMUM_BYTES = 16;

    /**
     * Length of the keys generated here: 160 bits, the size of a SHA-1 digest.
     */
    public const int GENERATED_BYTES = 20;

    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private function __construct(private readonly string $bytes) {}

    /**
     * A key from raw random bytes.
     *
     * @throws InvalidTotpSecretException When there are too few of them.
     */
    public static function fromBytes(string $bytes): self
    {
        if (strlen($bytes) < self::MINIMUM_BYTES) {
            throw InvalidTotpSecretException::tooShort(self::MINIMUM_BYTES);
        }

        return new self($bytes);
    }

    /**
     * A key as an app displays it: case, spaces and padding do not matter.
     *
     * @throws InvalidTotpSecretException When it is not base32, or too short.
     */
    public static function fromBase32(string $encoded): self
    {
        $encoded = rtrim(strtoupper(str_replace(' ', '', $encoded)), '=');

        if (preg_match('/^[A-Z2-7]*$/D', $encoded) !== 1) {
            throw InvalidTotpSecretException::notBase32();
        }

        $bytes = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($encoded) as $character) {
            // Only the bits not yet written are kept, so the buffer never overflows.
            $buffer = (($buffer << 5) | (int) strpos(self::ALPHABET, $character)) & 0xFFF;
            $bits += 5;

            if ($bits >= 8) {
                $bits -= 8;
                $bytes .= chr(($buffer >> $bits) & 0xFF);
            }
        }

        return self::fromBytes($bytes);
    }

    /**
     * The raw key, for the HMAC.
     */
    public function bytes(): string
    {
        return $this->bytes;
    }

    /**
     * The key as apps read it, without padding.
     */
    public function toBase32(): string
    {
        $encoded = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($this->bytes) as $byte) {
            $buffer = (($buffer << 8) | ord($byte)) & 0xFFF;
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $encoded .= self::ALPHABET[($buffer >> $bits) & 0x1F];
            }
        }

        return $bits === 0 ? $encoded : $encoded.self::ALPHABET[($buffer << (5 - $bits)) & 0x1F];
    }
}
