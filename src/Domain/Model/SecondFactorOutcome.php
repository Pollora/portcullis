<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * What became of a second factor attempt.
 */
enum SecondFactorOutcome
{
    case Passed;

    case Rejected;

    /**
     * Too many attempts: the code was not even looked at.
     */
    case LockedOut;
}
