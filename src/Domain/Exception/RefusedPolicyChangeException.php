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
    /**
     * @param  list<string>  $accounts  Logins of some of the accounts the change would harm.
     * @param  int  $harmed  How many accounts it would harm in all.
     */
    public function __construct(
        public readonly PolicyRefusal $reason,
        public readonly string $setting = '',
        public readonly array $accounts = [],
        public readonly int $harmed = 0,
    ) {
        parent::__construct(sprintf('Refused change of the two-factor policy: %s %s', $reason->value, $setting));
    }
}
