<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * An account still to be protected, and what is known about it.
 */
final readonly class PendingEnrolment
{
    /**
     * @param  int  $daysLeft  Days it may still put it off, 0 unless it is counting down.
     * @param  int|null  $remindedAt  When it was last sent a reminder.
     */
    public function __construct(
        public PendingAccount $account,
        public EnrolmentStanding $standing,
        public int $daysLeft = 0,
        public ?int $remindedAt = null,
    ) {}
}
