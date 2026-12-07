<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use Pollora\Portcullis\Application\Service\FollowUpEnrolments;
use Pollora\Portcullis\Domain\Model\EnrolmentStanding;
use Pollora\Portcullis\Domain\Model\PendingEnrolment;
use Pollora\Portcullis\Port\Out\ClockPort;

/**
 * The accounts still to be protected, as the settings screen lists them.
 */
final class PendingView
{
    public function __construct(
        private readonly FollowUpEnrolments $follow,
        private readonly ClockPort $clock,
    ) {}

    /**
     * @param  list<string>  $roles  Roles concerned.
     * @param  int  $total  Accounts without a second factor among them.
     * @return array{rows: list<array{name: string, login: string, status: string, overdue: bool, reminded: string|null}>, more: string|null}
     */
    public function data(array $roles, int $total): array
    {
        $rows = array_map($this->row(...), $this->follow->pending($roles));
        $more = $total - count($rows);

        return [
            'rows' => $rows,
            'more' => $more > 0
                /* translators: %d: number of accounts. */
                ? sprintf(_n('And %d more account.', 'And %d more accounts.', $more, 'portcullis'), $more)
                : null,
        ];
    }

    /**
     * @param  list<string>  $roles  Roles concerned.
     */
    public function remind(array $roles): string
    {
        $sent = $this->follow->remind($roles);

        return $sent === 0
            ? __('No reminder was sent: everyone listed was reminded in the last 24 hours, or the email could not leave.', 'portcullis')
            /* translators: %d: number of emails. */
            : sprintf(_n('%d reminder sent.', '%d reminders sent.', $sent, 'portcullis'), $sent);
    }

    /**
     * @return array{name: string, login: string, status: string, overdue: bool, reminded: string|null}
     */
    private function row(PendingEnrolment $enrolment): array
    {
        return [
            'name' => $enrolment->account->name,
            'login' => $enrolment->account->login,
            'status' => match ($enrolment->standing) {
                EnrolmentStanding::Optional => __('Not compulsory', 'portcullis'),
                EnrolmentStanding::NotStarted => __('Not signed in since it became compulsory', 'portcullis'),
                /* translators: %d: number of days. */
                EnrolmentStanding::Counting => sprintf(_n('%d day left', '%d days left', $enrolment->daysLeft, 'portcullis'), $enrolment->daysLeft),
                EnrolmentStanding::Overdue => __('Must set it up at next sign-in', 'portcullis'),
            },
            'overdue' => $enrolment->standing === EnrolmentStanding::Overdue,
            'reminded' => $enrolment->remindedAt === null
                ? null
                /* translators: %s: duration, e.g. "2 hours". */
                : sprintf(__('Reminded %s ago', 'portcullis'), human_time_diff($enrolment->remindedAt, $this->clock->now())),
        ];
    }
}
