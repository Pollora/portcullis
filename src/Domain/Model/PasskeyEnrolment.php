<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * What became of a passkey an account tried to add.
 */
enum PasskeyEnrolment
{
    case Added;

    /**
     * The account already has this very key.
     */
    case AlreadyKnown;

    /**
     * The answer did not prove anything: wrong challenge, domain or origin,
     * person not verified, or no challenge left to answer.
     */
    case Rejected;
}
