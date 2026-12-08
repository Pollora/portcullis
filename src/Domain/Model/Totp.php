<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * Time-based one-time passwords (RFC 6238), with the parameters every
 * authenticator app supports: SHA-1, 6 digits, 30 seconds.
 */
final class Totp
{
    public const int PERIOD = 30;

    public const int DIGITS = 6;

    /**
     * Periods of clock drift accepted on each side of the current one.
     */
    public const int DRIFT = 1;

    /**
     * The code of one period.
     */
    public static function codeAt(TotpSecret $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), $secret->bytes(), true);
        $offset = ord($hash[19]) & 0x0F;

        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * The period a typed code belongs to, `null` when it matches none.
     *
     * Only periods after `$lastUsed` qualify: a code that was accepted once must
     * not be accepted again, even while it is still on screen.
     *
     * @param  string  $code  Code as typed; spaces are ignored.
     * @param  int  $now  Current timestamp.
     * @param  int  $lastUsed  Period of the last code accepted, 0 when none was.
     */
    public static function matchingStep(TotpSecret $secret, string $code, int $now, int $lastUsed = 0): ?int
    {
        $code = str_replace(' ', '', $code);

        if (! self::looksLikeCode($code)) {
            return null;
        }

        $current = intdiv($now, self::PERIOD);

        for ($step = $current - self::DRIFT; $step <= $current + self::DRIFT; $step++) {
            if ($step > $lastUsed && hash_equals(self::codeAt($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * Whether a typed value has the shape of a code of an authenticator app.
     */
    public static function looksLikeCode(string $value): bool
    {
        return preg_match('/^\d{'.self::DIGITS.'}$/D', str_replace(' ', '', $value)) === 1;
    }
}
