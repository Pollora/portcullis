<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Carries a sign-in code to the owner of an account.
 *
 * Kept apart from {@see SecondFactorEventsPort}: those report what happened and
 * may be lost, this one is the second factor itself, and the caller must know
 * whether it left. The code must not be logged.
 */
interface EmailCodeSenderPort
{
    /**
     * @param  int  $minutes  How long the code works.
     * @return bool Whether the email left.
     */
    public function send(int $userId, string $code, int $minutes): bool;
}
