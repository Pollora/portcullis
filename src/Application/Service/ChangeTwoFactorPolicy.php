<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Closure;
use Pollora\Portcullis\Domain\Exception\RefusedPolicyChangeException;
use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsWriterPort;

/**
 * Applies what the administration asks to change, or refuses all of it.
 *
 * Nothing the screen greys out is trusted: a locked setting is refused here.
 * A session alone does not lower the protection: turning it off, sparing a role
 * lengthening the grace, allowing codes by email or an added method, or trusting
 * browsers longer asks for a proof of who is saving.
 */
final class ChangeTwoFactorPolicy
{
    public const int MAX_GRACE_DAYS = 365;

    public function __construct(
        private readonly ResolveTwoFactorPolicy $policy,
        private readonly TwoFactorSettingsWriterPort $writer,
    ) {}

    /**
     * @param  array<array-key, mixed>  $changes  Settings by name, as received.
     * @param  list<string>  $ownRoles  Roles of the person saving.
     * @param  bool  $protected  Whether that person already has a second factor.
     * @param  list<string>  $knownRoles  Roles of the installation.
     * @param  Closure(): (PolicyRefusal|null)  $confirm  Asked only when the protection is lowered, once
     *                                                    everything else is accepted; `null` when proven.
     * @param  list<string>  $knownMethods  Added methods registered on the installation.
     *
     * @throws RefusedPolicyChangeException
     */
    public function change(array $changes, array $ownRoles, bool $protected, array $knownRoles, Closure $confirm, array $knownMethods = []): void
    {
        if ($changes === []) {
            return;
        }

        $current = $this->policy->resolve();
        $enabled = $current->policy->enabled;
        $roles = $current->policy->requiredRoles;
        $email = $current->policy->emailCode;
        $trusted = $current->policy->trustedDays;
        $added = $current->policy->addedMethods;
        $save = [];

        foreach ($changes as $key => $value) {
            $source = match ($key) {
                ResolveTwoFactorPolicy::ENABLED => $current->enabled,
                ResolveTwoFactorPolicy::REQUIRED_ROLES => $current->requiredRoles,
                ResolveTwoFactorPolicy::GRACE_DAYS => $current->graceDays,
                ResolveTwoFactorPolicy::METHODS => $current->methods,
                ResolveTwoFactorPolicy::TRUSTED_DAYS => $current->trustedDays,
                default => throw new RefusedPolicyChangeException(PolicyRefusal::UnusableValue, (string) $key),
            };

            if ($source->locks()) {
                throw new RefusedPolicyChangeException(PolicyRefusal::Locked, $key);
            }

            if ($key === ResolveTwoFactorPolicy::ENABLED) {
                $enabled = $save[$key] = is_bool($value) ? $value : throw new RefusedPolicyChangeException(PolicyRefusal::UnusableValue, $key);
            } elseif ($key === ResolveTwoFactorPolicy::REQUIRED_ROLES) {
                $roles = $save[$key] = $this->roles($value, $current->policy->requiredRoles, $knownRoles);
            } elseif ($key === ResolveTwoFactorPolicy::METHODS) {
                $save[$key] = $this->methods($value, [...$current->policy->addedMethods, ...$knownMethods]);
                $email = in_array(TwoFactorPolicy::EMAIL, $save[$key], true);
                $added = array_diff($save[$key], TwoFactorPolicy::BUILT_IN);
            } elseif ($key === ResolveTwoFactorPolicy::TRUSTED_DAYS) {
                $trusted = $save[$key] = $this->days($value, TwoFactorPolicy::MAX_TRUSTED_DAYS, $key);
            } else {
                $save[ResolveTwoFactorPolicy::GRACE_DAYS] = $this->days($value, self::MAX_GRACE_DAYS, ResolveTwoFactorPolicy::GRACE_DAYS);
            }
        }

        $days = $save[ResolveTwoFactorPolicy::GRACE_DAYS] ?? $current->policy->graceDays;
        $lowers = $current->policy->enabled && (! $enabled
            || array_diff(array_intersect($current->policy->requiredRoles, $knownRoles), $roles) !== []
            || $days > $current->policy->graceDays
            || ($email && ! $current->policy->emailCode)
            || array_diff($added, $current->policy->addedMethods) !== []
            || $trusted > $current->policy->trustedDays);

        $next = new TwoFactorPolicy($enabled, $roles);

        if (! $protected && ! $current->policy->requires($ownRoles) && $next->requires($ownRoles)) {
            throw new RefusedPolicyChangeException(PolicyRefusal::WouldRequireYouFirst, ResolveTwoFactorPolicy::REQUIRED_ROLES);
        }

        $refusal = $lowers ? $confirm() : null;

        if ($refusal instanceof PolicyRefusal) {
            throw new RefusedPolicyChangeException($refusal);
        }

        $this->writer->save($save);
    }

    /**
     * A role that no longer exists is dropped; one that never was required is a mistake.
     *
     * @param  list<string>  $required  Roles required until now.
     * @param  list<string>  $known
     * @return list<string>
     */
    private function roles(mixed $value, array $required, array $known): array
    {
        if (! is_array($value)) {
            throw new RefusedPolicyChangeException(PolicyRefusal::UnusableValue, ResolveTwoFactorPolicy::REQUIRED_ROLES);
        }

        $roles = [];

        foreach ($value as $role) {
            if (! is_string($role)) {
                throw new RefusedPolicyChangeException(PolicyRefusal::UnusableValue, ResolveTwoFactorPolicy::REQUIRED_ROLES);
            }

            if (in_array($role, $known, true)) {
                $roles[] = $role;
            } elseif (! in_array($role, $required, true)) {
                throw new RefusedPolicyChangeException(PolicyRefusal::UnknownRole, $role);
            }
        }

        return array_values(array_unique($roles));
    }

    /**
     * A name nothing is registered under is a mistake, unless it was already
     * allowed: a plugin switched off for a while must not block the screen.
     *
     * @param  list<string>  $added  Added methods that may be named.
     * @return list<string>
     */
    private function methods(mixed $value, array $added): array
    {
        if (! is_array($value)) {
            throw new RefusedPolicyChangeException(PolicyRefusal::UnusableValue, ResolveTwoFactorPolicy::METHODS);
        }

        $methods = [];

        foreach ($value as $method) {
            if (! in_array($method, [...TwoFactorPolicy::BUILT_IN, ...$added], true)) {
                throw new RefusedPolicyChangeException(PolicyRefusal::UnusableValue, ResolveTwoFactorPolicy::METHODS);
            }

            $methods[] = $method;
        }

        return array_values(array_unique($methods));
    }

    private function days(mixed $value, int $max, string $setting): int
    {
        if (is_string($value) && preg_match('/^\d{1,3}$/D', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < 0 || $value > $max) {
            throw new RefusedPolicyChangeException(PolicyRefusal::UnusableValue, $setting);
        }

        return $value;
    }
}
