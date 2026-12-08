<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * The address an authenticator app reads from a QR code.
 *
 * The parameters are spelled out although they are the defaults: some apps
 * guess otherwise.
 */
final readonly class OtpauthUri
{
    /**
     * @param  string  $issuer  Name of the site, as the app lists it.
     * @param  string  $account  Login of the user.
     */
    public static function for(TotpSecret $secret, string $issuer, string $account): string
    {
        // A colon separates the two parts of the label.
        $issuer = trim(str_replace(':', ' ', $issuer));
        $account = trim(str_replace(':', ' ', $account));

        return 'otpauth://totp/'.rawurlencode($issuer).':'.rawurlencode($account).'?'.http_build_query([
            'secret' => $secret->toBase32(),
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => Totp::DIGITS,
            'period' => Totp::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
