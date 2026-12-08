<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * A sign-on whose password was accepted and whose second factor is still owed.
 *
 * It grants nothing: it only remembers who is signing on, and what they asked
 * for, until the code is typed.
 */
final readonly class PendingLogin
{
    /**
     * @param  int  $userId  Account signing on.
     * @param  bool  $remember  Whether "Remember Me" was ticked.
     * @param  string  $redirectTo  Where the sign-on was headed, unchecked; empty when unspecified.
     * @param  bool  $interim  Whether the sign-on happens in the session-expired overlay.
     * @param  string  $passwordFingerprint  Changes with the password, which cancels the pending sign-on.
     * @param  int  $expiresAt  Timestamp after which the password has to be typed again.
     * @param  bool  $enrolled  Whether the second factor was set up during this sign-on, which proves it.
     */
    public function __construct(
        public int $userId,
        public bool $remember,
        public string $redirectTo,
        public bool $interim,
        public string $passwordFingerprint,
        public int $expiresAt,
        public bool $enrolled = false,
    ) {}
}
