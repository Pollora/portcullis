<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Lets one request at a time send a code to an account.
 *
 * Without it, requests arriving together each read the same list of past sends,
 * and each send a code: the limits hold only one request after the other.
 *
 * @internal Implemented by the bundled stores. {@see SecondFactorStorePort} is
 *           kept as it was published.
 */
interface EmailSendLockPort
{
    /**
     * Never waits. What was read of the account before is not trusted after.
     *
     * @return bool `false` when another request is sending to this account.
     */
    public function lockEmailSend(int $userId): bool;

    public function unlockEmailSend(int $userId): void;
}
