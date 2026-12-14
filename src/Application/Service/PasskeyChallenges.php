<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyCeremony;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use SensitiveParameter;

/**
 * Hands out the random challenge an authenticator signs, and takes it back once.
 *
 * Kept on the server, one per account, bound to what it was issued for and to
 * the flow that asked for it: a sign-on, or a session. An answer is only
 * checked against a challenge this call removed, so that no answer, however
 * fast it is replayed, counts twice.
 */
final class PasskeyChallenges
{
    public const string ENROL = 'enrol';

    public const string SIGN_IN = 'sign-in';

    /**
     * A change on the security screen, confirmed with a passkey.
     */
    public const string CONFIRM = 'confirm';

    /**
     * Seconds a challenge lasts: the time the browser waits, and a margin.
     */
    public const int LIFETIME = PasskeyCeremony::TIMEOUT / 1000 + 60;

    public function __construct(
        private readonly PasskeyStorePort $store,
        private readonly ClockPort $clock,
    ) {}

    /**
     * A new challenge, which voids the one before.
     *
     * @param  string  $purpose  {@see self::ENROL}, {@see self::SIGN_IN} or {@see self::CONFIRM}.
     * @param  string  $flow  Secret token of the sign-on or the session.
     * @return string 32 random bytes.
     */
    public function issue(int $userId, string $purpose, #[SensitiveParameter] string $flow): string
    {
        $challenge = random_bytes(32);

        $this->store->savePasskeyChallenge($userId, implode(':', [
            $purpose,
            hash('sha256', $flow),
            $this->clock->now() + self::LIFETIME,
            Passkey::encode($challenge),
        ]));

        return $challenge;
    }

    /**
     * The challenge issued to this flow for this purpose, removed on the way.
     *
     * @return string|null `null` when there is none, it was issued to another
     *                     flow, it expired, or another request took it first.
     */
    public function take(int $userId, string $purpose, #[SensitiveParameter] string $flow): ?string
    {
        $stored = $this->store->passkeyChallenge($userId) ?? '';

        // purpose:sha256(flow):expiry:challenge, as issue() writes it.
        if (preg_match('/^([a-z-]+):([0-9a-f]{64}):(\d+):([A-Za-z0-9_-]+)$/D', $stored, $part) !== 1
            || $part[1] !== $purpose
            || ! hash_equals(hash('sha256', $flow), $part[2])) {
            return null;
        }

        if (! $this->store->takePasskeyChallenge($userId, $stored) || (int) $part[3] < $this->clock->now()) {
            return null;
        }

        return Passkey::decode($part[4]);
    }
}
