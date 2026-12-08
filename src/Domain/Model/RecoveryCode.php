<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * A single-use code that replaces the authenticator when it is lost.
 *
 * Sixteen characters out of 32 carry 80 bits, above the 64 NIST asks of a saved
 * recovery code. The alphabet leaves out the characters people confuse
 * (0 and O, 1 and I).
 */
final class RecoveryCode
{
    public const int LENGTH = 16;

    /**
     * How many codes a set holds.
     */
    public const int SET_SIZE = 10;

    private const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * A code from {@see self::LENGTH} random bytes, one per character.
     *
     * 256 is a multiple of 32: taking each byte modulo the alphabet size favours
     * no character.
     */
    public static function fromRandomBytes(string $bytes): string
    {
        $code = '';

        for ($position = 0; $position < self::LENGTH; $position++) {
            $code .= self::ALPHABET[ord($bytes[$position]) % 32];
        }

        return $code;
    }

    /**
     * The code as people read it: groups of four.
     */
    public static function format(string $code): string
    {
        return implode('-', str_split($code, 4));
    }

    /**
     * What was typed, as it was hashed; `null` when it cannot be a recovery code.
     *
     * Eight digits are accepted too: those are the backup codes of the
     * Two-Factor plugin, which keep working once taken over.
     */
    public static function normalise(string $typed): ?string
    {
        $code = strtoupper(str_replace([' ', '-'], '', $typed));

        return preg_match('/^(?:[A-HJ-NP-Z2-9]{'.self::LENGTH.'}|\d{8})$/D', $code) === 1 ? $code : null;
    }
}
