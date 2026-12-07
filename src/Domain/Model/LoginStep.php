<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * What a sign-on still owes after a correct password.
 */
enum LoginStep
{
    case None;

    case Code;

    /**
     * A second factor must be set up, and may still be put off.
     */
    case OfferEnrolment;

    case Enrolment;

    /**
     * Whether a password alone must not be accepted where no screen can be shown.
     */
    public function blocksPasswordAlone(): bool
    {
        return $this === self::Code || $this === self::Enrolment;
    }
}
