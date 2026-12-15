<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Port\Out\AnonymousChallengeStorePort;
use Pollora\Portcullis\Port\Out\ClockPort;
use SensitiveParameter;

/**
 * Hands out the challenge for a sign-in in which nobody has been named yet, and
 * takes it back once.
 *
 * {@see PasskeyChallenges} keeps one challenge per account, which needs the
 * account. Here the browser holds a random token and only its hash is kept, as
 * for {@see PendingLogins}. A challenge is read by removing it: an answer is
 * only checked against one this call removed, however fast it is replayed.
 */
final class AnonymousPasskeyChallenges
{
    /**
     * Seconds a challenge lasts: the time the browser waits, and a margin.
     */
    public const int LIFETIME = PasskeyChallenges::LIFETIME;

    public function __construct(
        private readonly AnonymousChallengeStorePort $store,
        private readonly ClockPort $clock,
    ) {}

    /**
     * @return array{string, string} The token to hand to the browser (to keep
     *                               apart from the page) and the challenge it signs.
     */
    public function issue(): array
    {
        $token = bin2hex(random_bytes(32));
        $challenge = random_bytes(32);

        $this->store->save($this->key($token), ($this->clock->now() + self::LIFETIME).':'.Passkey::encode($challenge), self::LIFETIME);

        return [$token, $challenge];
    }

    /**
     * The challenge issued with this token, once; `null` for a token that was
     * never issued, already used, or that outlived its challenge.
     */
    public function take(#[SensitiveParameter] string $token): ?string
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
            return null;
        }

        $stored = $this->store->take($this->key($token)) ?? '';

        // expiry:challenge, as issue() writes it.
        if (preg_match('/^(\d+):([A-Za-z0-9_-]+)$/D', $stored, $part) !== 1 || (int) $part[1] < $this->clock->now()) {
            return null;
        }

        return Passkey::decode($part[2]);
    }

    private function key(string $token): string
    {
        return hash('sha256', $token);
    }
}
