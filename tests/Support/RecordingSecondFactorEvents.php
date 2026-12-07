<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;

final class RecordingSecondFactorEvents implements SecondFactorEventsPort
{
    /** @var list<array<int, int|string|bool>> */
    public array $heard = [];

    public function enabled(int $userId): void
    {
        $this->heard[] = ['enabled', $userId];
    }

    public function disabled(int $userId, bool $byOperator): void
    {
        $this->heard[] = ['disabled', $userId, $byOperator];
    }

    public function recoveryCodesRenewed(int $userId): void
    {
        $this->heard[] = ['recoveryCodesRenewed', $userId];
    }

    public function recoveryCodeUsed(int $userId, int $remaining): void
    {
        $this->heard[] = ['recoveryCodeUsed', $userId, $remaining];
    }

    public function lockedOut(int $userId, int $lockedUntil, bool $long): void
    {
        $this->heard[] = ['lockedOut', $userId, $lockedUntil, $long];
    }
}
