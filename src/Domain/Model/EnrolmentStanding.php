<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * Where an account without a second factor stands.
 */
enum EnrolmentStanding
{
    /** Its role does not require one. */
    case Optional;

    /** Required, but it has not signed in since: nothing counts down yet. */
    case NotStarted;

    /** It may still put it off. */
    case Counting;

    /** It has to set one up at its next sign-in. */
    case Overdue;
}
