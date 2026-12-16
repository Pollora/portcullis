<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use Pollora\Portcullis\Port\Out\PasswordlessSettingPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;

/**
 * The browsers an account chose to be spared the second step on.
 *
 * A browser holds a random token, only its hash is kept. The policy is read
 * each time, so shortening or ending trust applies to the tokens already given.
 * Trust also ends with the password it was given under.
 *
 * An account of passkeys alone, on a site where a passkey signs in by itself, is
 * spared nothing: its passkey is the short way in, and a password with a cookie
 * would be a weaker one beside it.
 */
final class TrustedBrowsers
{
    /**
     * Browsers one account can trust; the oldest makes way.
     */
    public const int MAX = 10;

    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly TwoFactorPolicyPort $policy,
        private readonly ClockPort $clock,
        private readonly ?PasswordlessSettingPort $passwordless = null,
        private readonly ?PasskeyStorePort $passkeys = null,
    ) {}

    /**
     * Days a browser can be trusted, 0 when it cannot.
     */
    public function days(): int
    {
        $policy = $this->policy->policy();

        return $policy->enabled ? $policy->trustedDays : 0;
    }

    /**
     * Days a browser of this account can be trusted, 0 when it cannot.
     */
    public function daysFor(int $userId): int
    {
        return $this->passkeySuffices($userId) ? 0 : $this->days();
    }

    /**
     * @param  string  $password  Fingerprint of the password of the account.
     * @return array{string, int}|null The token for the browser and when it ends, `null` when trust is not offered.
     */
    public function trust(int $userId, string $password): ?array
    {
        $days = $this->daysFor($userId);

        if ($days === 0) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $browsers = $this->factors->trustedPassword($userId) === $password ? $this->factors->trustedBrowsers($userId) : [];
        $browsers[hash('sha256', $token)] = $this->clock->now();
        asort($browsers);

        $this->factors->saveTrustedBrowsers($userId, array_slice($browsers, -self::MAX, null, true), $password);

        return [$token, $this->clock->now() + $days * 86400];
    }

    /**
     * @param  string  $password  Fingerprint of the password of the account.
     */
    public function trusts(int $userId, ?string $token, string $password): bool
    {
        $days = $this->daysFor($userId);

        if ($days === 0 || $token === null || $this->factors->trustedPassword($userId) !== $password) {
            return false;
        }

        $since = $this->factors->trustedBrowsers($userId)[hash('sha256', $token)] ?? null;

        return $since !== null && $since + $days * 86400 > $this->clock->now();
    }

    /**
     * Keeps trust when WordPress rewrites the hash of an unchanged password,
     * which some installations do at every sign-in. To be called only with the
     * fingerprints around a password that was just accepted.
     */
    public function follow(int $userId, string $before, string $after): void
    {
        if ($before !== $after && $this->factors->trustedPassword($userId) === $before) {
            $this->factors->saveTrustedBrowsers($userId, $this->factors->trustedBrowsers($userId), $after);
        }
    }

    public function count(int $userId): int
    {
        return $this->passkeySuffices($userId) ? 0 : count($this->factors->trustedBrowsers($userId));
    }

    public function forget(int $userId): void
    {
        $this->factors->forgetTrustedBrowsers($userId);
    }

    private function passkeySuffices(int $userId): bool
    {
        return $this->passwordless?->enabled() === true
            && $this->passkeys instanceof PasskeyStorePort
            && $this->policy->policy()->passkeys
            && (new AccountFactors($this->factors, $this->passkeys))->isPasskeyOnly($userId);
    }
}
