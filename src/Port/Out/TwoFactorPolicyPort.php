<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;

/**
 * Tells what the installation asks of its accounts.
 */
interface TwoFactorPolicyPort
{
    public function policy(): TwoFactorPolicy;
}
