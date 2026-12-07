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
     * @param  list<string>  $problems  Settings that were ignored, and why.
     */
    public function __construct(
        public TwoFactorPolicy $policy,
        public SettingSource $enabled = SettingSource::Default,
        public SettingSource $requiredRoles = SettingSource::Default,
        public SettingSource $graceDays = SettingSource::Default,
        public array $problems = [],
    ) {}
}
