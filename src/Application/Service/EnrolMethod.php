<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;

/**
 * Turns an added method on for an account, once an answer proves it works.
 */
final class EnrolMethod
{
    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly SecondFactorMethodsPort $methods,
        private readonly GenerateRecoveryCodes $codes,
        private readonly SecondFactorEventsPort $events,
        private readonly TwoFactorPolicyPort $policy,
    ) {}

    /**
     * @return array<string, SecondFactorMethod> The methods the account can set up, by identifier.
     */
    public function offeredTo(int $userId): array
    {
        $allowed = $this->policy->policy()->addedMethods;

        return array_filter($this->methods->all(), static fn (SecondFactorMethod $method): bool => in_array($method->id(), $allowed, true)
            && $method->isAvailableFor($userId));
    }

    /**
     * @return list<string>|null The recovery codes, shown this once; `null` when the answer is wrong.
     */
    public function confirm(int $userId, SecondFactorMethod $method, string $answer): ?array
    {
        if ($answer === '' || ! $method->verify($userId, $answer)) {
            return null;
        }

        $this->factors->enableMethod($userId, $method->id());

        $codes = $this->codes->generate($userId);
        $this->events->enabled($userId, method: $method->label());

        return $codes;
    }
}
