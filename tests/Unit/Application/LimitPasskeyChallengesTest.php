<?php

declare(strict_types=1);

use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\LimitPasskeyChallenges;
use Pollora\Portcullis\Application\Service\ResolveClientIp;
use Pollora\Portcullis\Domain\Model\ClientIp;
use Pollora\Portcullis\Domain\Model\IpRange;
use Pollora\Portcullis\Domain\Model\ThrottlePolicy;
use Pollora\Portcullis\Domain\Model\ThrottleSettings;
use Pollora\Portcullis\Port\Out\ClientAddressPort;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;

const CHALLENGE_SECRET = 'a-secret-long-enough-for-the-challenge-counter';

/**
 * @param  list<IpRange>  $allowlist
 * @param  list<IpRange>  $proxies
 */
function challengeLimit(InMemoryAttemptStore $store, FrozenClock $clock, string $remote, array $allowlist = [], array $proxies = [], ?string $forwarded = null): LimitPasskeyChallenges
{
    $address = new class($remote, $forwarded) implements ClientAddressPort
    {
        public function __construct(private readonly string $remote, private readonly ?string $forwarded) {}

        public function remoteAddress(): string
        {
            return $this->remote;
        }

        public function forwardedFor(): ?string
        {
            return $this->forwarded;
        }
    };

    return new LimitPasskeyChallenges($store, new DeriveSubjects(CHALLENGE_SECRET), new ResolveClientIp, $address, $clock, new ThrottleSettings(ThrottlePolicy::defaults(), $proxies, $allowlist, CHALLENGE_SECRET, true));
}

/** How many of `$count` requests are allowed. */
function allowedOf(LimitPasskeyChallenges $limit, int $count): int
{
    return count(array_filter(array_map(static fn (): bool => $limit->allows(), range(1, $count))));
}

it('gives an address a fixed number of challenges per window, and more in the next one', function (): void {
    $store = new InMemoryAttemptStore;
    $clock = new FrozenClock(1_200_000);
    $limit = challengeLimit($store, $clock, '203.0.113.7');

    expect(allowedOf($limit, LimitPasskeyChallenges::MAXIMUM + 5))->toBe(LimitPasskeyChallenges::MAXIMUM);

    $clock->advance(LimitPasskeyChallenges::WINDOW);

    expect($limit->allows())->toBeTrue();
});

it('counts each address apart, and never locks one out', function (): void {
    $store = new InMemoryAttemptStore;
    $clock = new FrozenClock(1_200_000);
    allowedOf(challengeLimit($store, $clock, '203.0.113.7'), LimitPasskeyChallenges::MAXIMUM + 1);
    $subjects = new DeriveSubjects(CHALLENGE_SECRET);
    $ip = ClientIp::tryFromString('203.0.113.7') ?? throw new RuntimeException('No address.');

    expect(challengeLimit($store, $clock, '203.0.113.8')->allows())->toBeTrue()
        ->and($store->lockedUntil([$subjects->forIp($ip), $subjects->forPasskeyChallenges($ip, intdiv(1_200_000, LimitPasskeyChallenges::WINDOW))], 1_200_000))->toBeNull()
        ->and($subjects->forPasskeyChallenges($ip, 1)->equals($subjects->forIp($ip)))->toBeFalse();
});

it('does not count an allowlisted address', function (): void {
    $limit = challengeLimit(new InMemoryAttemptStore, new FrozenClock(1_200_000), '10.0.0.4', [IpRange::fromString('10.0.0.0/24')]);

    expect(allowedOf($limit, LimitPasskeyChallenges::MAXIMUM + 5))->toBe(LimitPasskeyChallenges::MAXIMUM + 5);
});

it('counts the visitor behind a trusted proxy, not the proxy', function (): void {
    $store = new InMemoryAttemptStore;
    $clock = new FrozenClock(1_200_000);
    $proxies = [IpRange::fromString('10.0.0.1/32')];
    allowedOf(challengeLimit($store, $clock, '10.0.0.1', [], $proxies, '203.0.113.7'), LimitPasskeyChallenges::MAXIMUM);

    expect(challengeLimit($store, $clock, '10.0.0.1', [], $proxies, '203.0.113.7')->allows())->toBeFalse()
        ->and(challengeLimit($store, $clock, '10.0.0.1', [], $proxies, '203.0.113.8')->allows())->toBeTrue();
});

it('refuses a request whose address cannot be read, since nothing could cap it', function (): void {
    expect(challengeLimit(new InMemoryAttemptStore, new FrozenClock(1_200_000), '')->allows())->toBeFalse();
});
