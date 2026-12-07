<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * The policy in force, with where each of its settings comes from.
 */
final readonly class ResolvedTwoFactorPolicy
{
    /**
     * @param  SettingSource  $enabled  Source of {@see TwoFactorPolicy::$enabled}.
     * @param  SettingSource  $requiredRoles  Source of {@see TwoFactorPolicy::$requiredRoles}.
     * @param  SettingSource  $graceDays  Source of {@see TwoFactorPolicy::$graceDays}.
     * @param  SettingSource  $methods  Source of {@see TwoFactorPolicy::$emailCode}.
     * @param  SettingSource  $trustedDays  Source of {@see TwoFactorPolicy::$trustedDays}.
     * @param  list<IgnoredSetting>  $ignored  Settings written somewhere that could not be used.
     */
    public function __construct(
        public TwoFactorPolicy $policy,
        public SettingSource $enabled = SettingSource::Default,
        public SettingSource $requiredRoles = SettingSource::Default,
        public SettingSource $graceDays = SettingSource::Default,
        public array $ignored = [],
        public SettingSource $methods = SettingSource::Default,
        public SettingSource $trustedDays = SettingSource::Default,
    ) {}
}
