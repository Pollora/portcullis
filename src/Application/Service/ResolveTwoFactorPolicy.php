<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\ResolvedTwoFactorPolicy;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;

/**
 * Builds the second factor policy from the layers it can be written in.
 *
 * Each setting is resolved on its own: the first layer holding a usable value
 * wins, so a file may fix the required roles and leave the grace to the
 * administration. A value that cannot be understood is reported and the next
 * layer applies — never silently.
 */
final class ResolveTwoFactorPolicy implements TwoFactorPolicyPort
{
    public const string ENABLED = 'enabled';

    public const string REQUIRED_ROLES = 'require_roles';

    public const string GRACE_DAYS = 'grace_days';

    /**
     * @param  list<TwoFactorSettingsLayerPort>  $layers  From the strongest to the weakest.
     */
    public function __construct(private readonly array $layers) {}

    public function policy(): TwoFactorPolicy
    {
        return $this->resolve()->policy;
    }

    public function resolve(): ResolvedTwoFactorPolicy
    {
        $values = [];
        $sources = [];
        $problems = [];

        foreach ($this->layers as $layer) {
            $source = $layer->source();
            $section = $layer->section();

            if ($section === null) {
                continue;
            }

            if (! is_array($section)) {
                $problems[] = sprintf('The two-factor settings from the %s are ignored: an array is expected.', $source->value);

                continue;
            }

            foreach ($section as $key => $raw) {
                if ($raw === null) {
                    continue;
                }

                $value = match ($key) {
                    self::ENABLED => $this->boolean($raw),
                    self::REQUIRED_ROLES => $this->roles($raw),
                    self::GRACE_DAYS => $this->days($raw),
                    default => null,
                };

                if ($value === null) {
                    $problems[] = sprintf('The two-factor setting "%s" from the %s is ignored: unknown name or unusable value.', $key, $source->value);
                } elseif (! array_key_exists($key, $values)) {
                    $values[$key] = $value;
                    $sources[$key] = $source;
                }
            }
        }

        $enabled = $values[self::ENABLED] ?? false;
        $roles = $values[self::REQUIRED_ROLES] ?? [];
        $days = $values[self::GRACE_DAYS] ?? TwoFactorPolicy::DEFAULT_GRACE_DAYS;

        return new ResolvedTwoFactorPolicy(
            new TwoFactorPolicy(
                $enabled === true,
                is_array($roles) ? $roles : [],
                is_int($days) ? $days : TwoFactorPolicy::DEFAULT_GRACE_DAYS,
            ),
            $sources[self::ENABLED] ?? SettingSource::Default,
            $sources[self::REQUIRED_ROLES] ?? SettingSource::Default,
            $sources[self::GRACE_DAYS] ?? SettingSource::Default,
            $problems,
        );
    }

    private function boolean(mixed $raw): ?bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }

        return match (strtolower(trim((string) $raw))) {
            'true', '1', 'on', 'yes', 'enabled' => true,
            'false', '0', 'off', 'no', 'disabled' => false,
            default => null,
        };
    }

    /**
     * A list of role slugs, or the same written with commas.
     *
     * @return list<string>|null
     */
    private function roles(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }

        if (! is_array($raw)) {
            return null;
        }

        $roles = [];

        foreach ($raw as $role) {
            if (! is_string($role)) {
                return null;
            }

            if (trim($role) !== '') {
                $roles[] = trim($role);
            }
        }

        return $roles;
    }

    /**
     * A number of days, a negative one counting as none.
     */
    private function days(mixed $raw): ?int
    {
        if (is_string($raw) && preg_match('/^-?\d+$/D', trim($raw)) === 1) {
            $raw = (int) trim($raw);
        }

        return is_int($raw) ? max(0, $raw) : null;
    }
}
