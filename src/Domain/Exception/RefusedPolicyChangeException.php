<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Exception;

use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use RuntimeException;

/**
 * A change of the second factor policy that must not be saved.
 */
final class RefusedPolicyChangeException extends RuntimeException
{
    public function __construct(
        public readonly PolicyRefusal $reason,
        public readonly string $setting = '',
    ) {
        parent::__construct(sprintf('Refused change of the two-factor policy: %s %s', $reason->value, $setting));
    }
}
