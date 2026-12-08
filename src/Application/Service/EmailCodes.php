<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\EmailCodeDelivery;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\EmailCodeSenderPort;
use Pollora\Portcullis\Port\Out\EmailSendLockPort;
use Pollora\Portcullis\Port\Out\RecoveryCodeHasherPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * Sends and checks the codes of the accounts that receive them by email.
 *
 * One code per account at a time, kept hashed, good once and for a few minutes.
 * Sending is limited: whoever knows a password must not be able to fill the
 * mailbox of its owner. Wrong codes are counted by {@see VerifySecondFactor}.
 */
final class EmailCodes
{
    /**
     * Seconds a code works.
     */
    public const int LIFETIME = 600;

    /**
     * Seconds before another code can be asked for.
     */
    public const int PAUSE = 60;

    public const int PER_HOUR = 5;

    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly RecoveryCodeHasherPort $hasher,
        private readonly EmailCodeSenderPort $sender,
        private readonly ClockPort $clock,
    ) {}

    /**
     * @param  bool  $again  Asked for by the person, who may not have received the last one.
     */
    public function send(int $userId, bool $again = false): EmailCodeDelivery
    {
        $lock = $this->factors instanceof EmailSendLockPort ? $this->factors : null;

        // The request holding the lock is sending the code this one asks for.
        if ($lock?->lockEmailSend($userId) === false) {
            return EmailCodeDelivery::AlreadySent;
        }

        try {
            return $this->sendUnlessLimited($userId, $again);
        } finally {
            $lock?->unlockEmailSend($userId);
        }
    }

    /**
     * Uses up the code when it is the one sent.
     *
     * @param  string  $code  Digits, spaces allowed.
     */
    public function accept(int $userId, string $code): bool
    {
        $hash = $this->factors->emailCodeHash($userId);
        $sends = $this->factors->emailCodeSends($userId);

        if ($hash === null || $sends === [] || max($sends) <= $this->clock->now() - self::LIFETIME) {
            return false;
        }

        return $this->hasher->verify(str_replace(' ', '', $code), $hash)
            && $this->factors->consumeEmailCode($userId, $hash);
    }

    private function sendUnlessLimited(int $userId, bool $again): EmailCodeDelivery
    {
        $now = $this->clock->now();
        $sends = array_values(array_filter($this->factors->emailCodeSends($userId), static fn (int $at): bool => $at > $now - 3600));
        $last = $sends === [] ? null : max($sends);

        if ($this->factors->emailCodeHash($userId) !== null && $last !== null && $last > $now - self::LIFETIME
            && (! $again || $last > $now - self::PAUSE)
        ) {
            return EmailCodeDelivery::AlreadySent;
        }

        if (count($sends) >= self::PER_HOUR) {
            return EmailCodeDelivery::TooMany;
        }

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        if (! $this->sender->send($userId, $code, intdiv(self::LIFETIME, 60))) {
            return EmailCodeDelivery::Failed;
        }

        $sends[] = $now;
        $this->factors->saveEmailCode($userId, $this->hasher->hash($code), $sends);

        return EmailCodeDelivery::Sent;
    }
}
