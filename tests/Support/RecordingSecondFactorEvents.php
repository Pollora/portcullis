<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Domain\Model\EnrolmentStanding;
use Pollora\Portcullis\Port\Out\CodeMethodEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;

final class RecordingSecondFactorEvents implements CodeMethodEventsPort, SecondFactorEventsPort
{
    /** @var list<array<int, int|string|bool>> */
    public array $heard = [];

    /** @var list<int> Accounts whose reminder cannot leave. */
    public array $undeliverable = [];

    public function enabled(int $userId, bool $byEmail = false, ?string $method = null): void
    {
        if ($method !== null) {
            $this->heard[] = ['enabled with '.$method, $userId];

            return;
        }

        $this->heard[] = $byEmail ? ['enabled by email', $userId] : ['enabled', $userId];
    }

    public function disabled(int $userId, bool $byOperator): void
    {
        $this->heard[] = ['disabled', $userId, $byOperator];
    }

    public function codeMethodRemoved(int $userId, string $method): void
    {
        $this->heard[] = ['codeMethodRemoved', $userId, $method];
    }

    public function recoveryCodesRenewed(int $userId): void
    {
        $this->heard[] = ['recoveryCodesRenewed', $userId];
    }

    public function recoveryCodeUsed(int $userId, int $remaining): void
    {
        $this->heard[] = ['recoveryCodeUsed', $userId, $remaining];
    }

    public function reminder(int $userId, EnrolmentStanding $standing, int $daysLeft): bool
    {
        $this->heard[] = ['reminder', $userId, $standing->name, $daysLeft];

        return ! in_array($userId, $this->undeliverable, true);
    }

    public function lockedOut(int $userId, int $lockedUntil, bool $long): void
    {
        $this->heard[] = ['lockedOut', $userId, $lockedUntil, $long];
    }
}
