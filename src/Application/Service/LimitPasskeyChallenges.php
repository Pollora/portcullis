<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\ClientIp;
use Pollora\Portcullis\Domain\Model\ThrottleSettings;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Port\Out\ClientAddressPort;
use Pollora\Portcullis\Port\Out\ClockPort;

/**
 * Caps the challenges one address is given for a sign-in without password.
 *
 * Anyone may ask for one, and each is kept until it expires: without a cap, a
 * script fills the storage. Requests are counted per fixed window, in the store
 * that counts failures, which increments atomically; the counter has a key of
 * its own and is never locked, so asking too often never stops a password.
 */
final class LimitPasskeyChallenges
{
    /**
     * Challenges an address may be given in one window.
     */
    public const int MAXIMUM = 30;

    /**
     * Length of a window, in seconds.
     */
    public const int WINDOW = 600;

    public function __construct(
        private readonly AttemptStorePort $store,
        private readonly DeriveSubjects $subjects,
        private readonly ResolveClientIp $resolver,
        private readonly ClientAddressPort $address,
        private readonly ClockPort $clock,
        private readonly ThrottleSettings $settings,
    ) {}

    /**
     * Counts this request, and says whether the address may be given a challenge.
     *
     * An allowlisted address is not counted. A request with no usable address is
     * refused, since nothing could cap it.
     */
    public function allows(): bool
    {
        $ip = $this->resolver->resolve($this->address->remoteAddress(), $this->address->forwardedFor(), $this->settings->trustedProxies());

        if (! $ip instanceof ClientIp) {
            return false;
        }

        foreach ($this->settings->allowlist() as $range) {
            if ($range->contains($ip)) {
                return true;
            }
        }

        $now = $this->clock->now();
        $window = intdiv($now, self::WINDOW);
        $state = $this->store->recordFailure($this->subjects->forPasskeyChallenges($ip, $window), $now, ($window + 1) * self::WINDOW);

        return $state->failures() <= self::MAXIMUM;
    }
}
