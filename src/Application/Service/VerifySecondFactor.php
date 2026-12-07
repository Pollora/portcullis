<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Closure;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\RecoveryCode;
use Pollora\Portcullis\Domain\Model\ScopePolicy;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Domain\Model\Subject;
use Pollora\Portcullis\Domain\Model\ThrottlePolicy;
use Pollora\Portcullis\Domain\Model\Totp;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\RecoveryCodeHasherPort;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\SecretCipherPort;

/**
 * Checks the code typed after a correct password.
 *
 * Whoever gets here already knows the password, so the counter is separate from
 * the login one — which a correct password clears — and does not follow its
 * settings: it applies even when the brute-force protection is off.
 *
 * An attempt is counted **before** its code is checked, and forgotten when it
 * turns out right. Counting afterwards would let any number of simultaneous
 * requests be checked before the first one is recorded.
 *
 * Nothing here fails open: a storage or decryption error reaches the caller. An
 * authenticator key that cannot be read is found out before anything is counted,
 * so that a restored dump does not lock people out for typing correct codes.
 */
final class VerifySecondFactor
{
    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly SecretCipherPort $cipher,
        private readonly RecoveryCodeHasherPort $hasher,
        private readonly AttemptStorePort $attempts,
        private readonly DeriveSubjects $subjects,
        private readonly ClockPort $clock,
        private readonly SecondFactorEventsPort $events,
        private readonly EmailCodes $emails,
        private readonly SecondFactorMethodsPort $methods,
    ) {}

    /**
     * @param  string  $code  What the second factor of the account asks for, or a recovery code.
     *
     * @throws MissingEncryptionKeyException
     * @throws UndecryptableSecretException
     */
    public function verify(int $userId, string $code): SecondFactorOutcome
    {
        $secret = Totp::looksLikeCode($code) ? $this->secret($userId) : null;

        return $this->counted($userId, fn (int $now): bool => $this->matches($userId, $code, $secret, $now));
    }

    /**
     * Runs a check under the limit of wrong answers of the second factor, for
     * whatever else proves who is asking — the password, before a first setup.
     *
     * @param  Closure(int): bool  $check  Given the current time.
     */
    public function counted(int $userId, Closure $check): SecondFactorOutcome
    {
        $subject = $this->subjects->forSecondFactor($userId);
        $now = $this->clock->now();

        if ($this->attempts->lockedUntil([$subject], $now) !== null) {
            return SecondFactorOutcome::LockedOut;
        }

        $policy = ThrottlePolicy::defaults();
        $scope = ThrottlePolicy::forSecondFactor();
        $state = $this->attempts->recordFailure($subject, $now, $now + $policy->retriesValidity());

        if ($state->failures() > $scope->maxRetries()) {
            return SecondFactorOutcome::LockedOut;
        }

        if ($check($now)) {
            $this->attempts->clear([$subject]);

            return SecondFactorOutcome::Passed;
        }

        if ($state->failures() === $scope->maxRetries()) {
            $this->lockOut($userId, $subject, $scope, $state->lockouts(), $now);
        }

        return SecondFactorOutcome::Rejected;
    }

    /**
     * Whether wrong answers have put the second factor of the account on hold.
     */
    public function isLockedOut(int $userId): bool
    {
        return $this->attempts->lockedUntil([$this->subjects->forSecondFactor($userId)], $this->clock->now()) !== null;
    }

    /**
     * Whether the codes of the authenticator app can be checked here.
     */
    public function canReadAuthenticator(int $userId): bool
    {
        try {
            return $this->secret($userId) instanceof TotpSecret;
        } catch (MissingEncryptionKeyException|UndecryptableSecretException) {
            return false;
        }
    }

    private function lockOut(int $userId, Subject $subject, ScopePolicy $scope, int $previousLockouts, int $now): void
    {
        $until = $now + $scope->durationFor($previousLockouts);
        $long = $scope->isLongLockout($previousLockouts);

        $this->attempts->lock($subject, $until, $scope->maxRetries(), $long);
        $this->events->lockedOut($userId, $until, $long);
    }

    private function matches(int $userId, string $code, ?TotpSecret $secret, int $now): bool
    {
        $method = $this->factors->method($userId);

        if ($method !== null) {
            return $this->matchesRecoveryCode($userId, $code)
                || ($code !== '' && $this->methods->find($method)?->verify($userId, $code) === true);
        }

        if (! Totp::looksLikeCode($code)) {
            return $this->matchesRecoveryCode($userId, $code);
        }

        // Which kind of code is looked for is the account's, never the request's:
        // a mailbox must not stand in for an authenticator app.
        if (! $secret instanceof TotpSecret) {
            return $this->factors->usesEmail($userId) && $this->emails->accept($userId, $code);
        }

        $step = Totp::matchingStep($secret, $code, $now, $this->factors->lastTotpStep($userId));

        return $step !== null && $this->factors->advanceTotpStep($userId, $step);
    }

    private function secret(int $userId): ?TotpSecret
    {
        $sealed = $this->factors->totpSecret($userId);

        return $sealed === null ? null : TotpSecret::fromBase32($this->cipher->open($sealed, $userId));
    }

    private function matchesRecoveryCode(int $userId, string $code): bool
    {
        $code = RecoveryCode::normalise($code);

        if ($code === null) {
            return false;
        }

        foreach ($this->factors->recoveryCodeHashes($userId) as $hash) {
            if ($this->hasher->verify($code, $hash)) {
                if (! $this->factors->consumeRecoveryCode($userId, $hash)) {
                    return false;
                }

                $this->events->recoveryCodeUsed($userId, count($this->factors->recoveryCodeHashes($userId)));

                return true;
            }
        }

        return false;
    }
}
