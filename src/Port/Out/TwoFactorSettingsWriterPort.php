<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Saves the second factor settings the administration is allowed to decide.
 */
interface TwoFactorSettingsWriterPort
{
    /**
     * Keeps these settings, and leaves the others as they were.
     *
     * @param  array<string, bool|int|list<string>>  $settings
     */
    public function save(array $settings): void;
}
