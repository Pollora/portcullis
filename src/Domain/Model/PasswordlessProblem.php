<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * Why signing in with a passkey alone is on but cannot be offered.
 */
enum PasswordlessProblem: string
{
    /** The second factor is off: the sign-on never reaches the passkey. */
    case SecondFactorOff = 'second_factor_off';

    /** Passkeys are not among the methods. */
    case PasskeysNotAllowed = 'passkeys_not_allowed';

    /** The WebAuthn library is not installed. */
    case LibraryMissing = 'library_missing';

    /** Browsers only offer passkeys over HTTPS, under a domain name. */
    case NoSecureDomain = 'no_secure_domain';
}
