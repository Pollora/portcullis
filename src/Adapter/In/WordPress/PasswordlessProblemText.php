<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Domain\Model\PasswordlessProblem;

/**
 * What an administrator reads when signing in with a passkey alone cannot work:
 * the same words on the settings screen and in Site Health.
 */
final class PasswordlessProblemText
{
    public static function of(PasswordlessProblem $problem): string
    {
        return match ($problem) {
            PasswordlessProblem::SecondFactorOff => __('Signing in with a passkey alone is on, but needs the second factor to be on: it does nothing until then.', 'portcullis'),
            PasswordlessProblem::PasskeysNotAllowed => __('Signing in with a passkey alone is on, but passkeys are not allowed: it does nothing until they are.', 'portcullis'),
            PasswordlessProblem::LibraryMissing => __('Signing in with a passkey alone is on, but cannot work until the WebAuthn library is installed: composer require web-auth/webauthn-lib.', 'portcullis'),
            PasswordlessProblem::NoSecureDomain => __('Signing in with a passkey alone is on, but browsers only offer passkeys to a site served over HTTPS under a domain name.', 'portcullis'),
        };
    }
}
