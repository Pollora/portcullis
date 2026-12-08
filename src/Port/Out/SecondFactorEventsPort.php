<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\EnrolmentStanding;

/**
 * Hears what happens to the second factor of an account.
 *
 * Kept apart from {@see LockoutNotifierPort}: those lockouts are about an
 * address or a login someone typed, these about an account whose password is
 * already known. An implementation must not throw — a mail server that is down
 * must not keep anybody out.
 */
interface SecondFactorEventsPort
{
    /**
     * @param  bool  $byEmail  Codes by email rather than an authenticator app.
     */
    public function enabled(int $userId, bool $byEmail = false, ?string $method = null): void;

    /**
     * @param  bool  $byOperator  Removed from the command line rather than by the account itself.
     */
    public function disabled(int $userId, bool $byOperator): void;

    public function recoveryCodesRenewed(int $userId): void;

    public function recoveryCodeUsed(int $userId, int $remaining): void;

    public function lockedOut(int $userId, int $lockedUntil, bool $long): void;

    /**
     * An administrator asks the account to set a second factor up.
     *
     * @param  int  $daysLeft  Days it may still put it off, when it is counting down.
     * @return bool Whether the reminder left.
     */
    public function reminder(int $userId, EnrolmentStanding $standing, int $daysLeft): bool;
}
