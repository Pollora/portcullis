<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * Turns codes by email on for an account, once a code proves they reach it.
 *
 * Whether the site allows them is the caller's to check.
 */
final class EnrolEmail
{
    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly EmailCodes $emails,
        private readonly GenerateRecoveryCodes $codes,
        private readonly SecondFactorEventsPort $events,
    ) {}

    /**
     * @return list<string>|null The recovery codes, shown this once; `null` when the code is wrong.
     */
    public function confirm(int $userId, string $code): ?array
    {
        if (! $this->emails->accept($userId, $code)) {
            return null;
        }

        $this->factors->enableEmail($userId);

        $codes = $this->codes->generate($userId);
        $this->events->enabled($userId, true);

        return $codes;
    }
}
