<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\EnrolmentStanding;
use Pollora\Portcullis\Domain\Model\PendingAccount;
use Pollora\Portcullis\Domain\Model\PendingEnrolment;
use Pollora\Portcullis\Port\Out\AccountDirectoryPort;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * Who has yet to set a second factor up, and reminding them.
 */
final class FollowUpEnrolments
{
    /** Accounts shown, and reminded, at a time. */
    public const int BATCH = 50;

    /** An account is not reminded again before this. */
    public const int QUIET_SECONDS = 86400;

    public function __construct(
        private readonly AccountDirectoryPort $accounts,
        private readonly SecondFactorStorePort $factors,
        private readonly SecondFactorRequirement $requirement,
        private readonly SecondFactorEventsPort $events,
        private readonly ClockPort $clock,
    ) {}

    /**
     * @param  list<string>  $roles  Roles concerned.
     * @return list<PendingEnrolment>
     */
    public function pending(array $roles): array
    {
        return array_map($this->standing(...), $this->accounts->unprotected($roles, self::BATCH));
    }

    /**
     * Reminds the next accounts that were not reminded lately. Who they are is
     * decided here, never by the request that asks for it.
     *
     * @param  list<string>  $roles  Roles concerned.
     * @return int How many reminders left.
     */
    public function remind(array $roles): int
    {
        $now = $this->clock->now();
        $sent = 0;

        foreach ($this->accounts->unprotected($roles, self::BATCH, $now - self::QUIET_SECONDS) as $account) {
            $enrolment = $this->standing($account);

            if ($this->events->reminder($account->id, $enrolment->standing, $enrolment->daysLeft)) {
                $this->factors->markReminded($account->id, $now);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Reads the countdown the way the sign-on does, without starting it.
     */
    private function standing(PendingAccount $account): PendingEnrolment
    {
        $standing = EnrolmentStanding::Optional;
        $days = 0;

        if ($this->requirement->isRequiredFor($account->roles)) {
            $standing = EnrolmentStanding::NotStarted;

            if ($this->factors->graceStartedAt($account->id) !== null) {
                $days = $this->requirement->daysLeft($account->id);
                $standing = $days > 0 ? EnrolmentStanding::Counting : EnrolmentStanding::Overdue;
            }
        }

        return new PendingEnrolment($account, $standing, $days, $this->factors->remindedAt($account->id));
    }
}
