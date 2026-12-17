<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\IgnoredSetting;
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

    public const string METHODS = 'methods';

    public const string TRUSTED_DAYS = 'trusted_devices_days';

    public const string PASSWORDLESS = 'passwordless';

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
        $ignored = [];

        foreach ($this->layers as $layer) {
            $source = $layer->source();
            $section = $layer->section();

            if ($section === null) {
                continue;
            }

            if (! is_array($section)) {
                $ignored[] = new IgnoredSetting($source);

                continue;
            }

            foreach ($section as $key => $raw) {
                if ($raw === null) {
                    continue;
                }

                $value = match ($key) {
                    self::ENABLED, self::PASSWORDLESS => $this->boolean($raw),
                    self::REQUIRED_ROLES => $this->roles($raw),
                    self::GRACE_DAYS => $this->days($raw),
                    self::METHODS => $this->methods($raw),
                    self::TRUSTED_DAYS => $this->trustedDays($raw),
                    default => null,
                };

                if ($value === null) {
                    $ignored[] = new IgnoredSetting($source, (string) $key);
                } elseif (! array_key_exists($key, $values)) {
                    $values[$key] = $value;
                    $sources[$key] = $source;
                }
            }
        }

        $enabled = $values[self::ENABLED] ?? false;
        $roles = $values[self::REQUIRED_ROLES] ?? [];
        $days = $values[self::GRACE_DAYS] ?? TwoFactorPolicy::DEFAULT_GRACE_DAYS;

        $methods = $values[self::METHODS] ?? [];
        $trusted = $values[self::TRUSTED_DAYS] ?? 0;

        return new ResolvedTwoFactorPolicy(
            new TwoFactorPolicy(
                $enabled === true,
                is_array($roles) ? $roles : [],
                is_int($days) ? $days : TwoFactorPolicy::DEFAULT_GRACE_DAYS,
                is_array($methods) && in_array(TwoFactorPolicy::EMAIL, $methods, true),
                is_int($trusted) ? $trusted : 0,
                is_array($methods) ? array_values(array_unique(array_diff($methods, TwoFactorPolicy::BUILT_IN))) : [],
                // Unless the methods are named, passkeys are offered as soon as they can be.
                ! array_key_exists(self::METHODS, $values) || (is_array($methods) && in_array(TwoFactorPolicy::PASSKEY, $methods, true)),
            ),
            $sources[self::ENABLED] ?? SettingSource::Default,
            $sources[self::REQUIRED_ROLES] ?? SettingSource::Default,
            $sources[self::GRACE_DAYS] ?? SettingSource::Default,
            $ignored,
            $sources[self::METHODS] ?? SettingSource::Default,
            $sources[self::TRUSTED_DAYS] ?? SettingSource::Default,
            ($values[self::PASSWORDLESS] ?? false) === true,
            $sources[self::PASSWORDLESS] ?? SettingSource::Default,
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
     * A number of days within bounds: too long a trust is not shortened silently.
     */
    private function trustedDays(mixed $raw): ?int
    {
        $days = $this->days($raw);

        return $days === null || $days > TwoFactorPolicy::MAX_TRUSTED_DAYS ? null : $days;
    }

    /**
     * Names of methods, built in or added: one that cannot be a name makes the
     * whole value unusable. An added method may be registered later than this is
     * read, so the settings screen says which names nothing answers to.
     *
     * @return list<string>|null
     */
    private function methods(mixed $raw): ?array
    {
        $methods = $this->roles($raw);

        return $methods === null || preg_grep(TwoFactorPolicy::METHOD_NAME, $methods, PREG_GREP_INVERT) !== []
            ? null
            : $methods;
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
