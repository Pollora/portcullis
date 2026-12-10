<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\PasskeyRelyingPartyPort;

/**
 * A site that is whatever the test says: by default, one browsers refuse passkeys to.
 */
final class FixedPasskeyRelyingParty implements PasskeyRelyingPartyPort
{
    public function __construct(public ?PasskeyRelyingParty $party = null) {}

    public function relyingParty(): ?PasskeyRelyingParty
    {
        return $this->party;
    }
}
