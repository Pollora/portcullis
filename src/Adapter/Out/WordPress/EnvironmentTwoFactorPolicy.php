<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;

/**
 * Reads the second factor policy from constants or the environment.
 *
 * Off unless `PORTCULLIS_2FA` says otherwise. Setting it to false again is the
 * way back in for a site nobody can pass the second step of.
 */
final class EnvironmentTwoFactorPolicy implements TwoFactorPolicyPort
{
    public const string ENABLED = 'PORTCULLIS_2FA';

    public function __construct(private readonly EnvironmentReader $reader = new EnvironmentReader) {}

    public function policy(): TwoFactorPolicy
    {
        return new TwoFactorPolicy($this->reader->bool(self::ENABLED, false));
    }
}
