<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;

/**
 * Tells what the site is to authenticators.
 *
 * @internal Implemented by the bundled adapter.
 */
interface PasskeyRelyingPartyPort
{
    /**
     * @return PasskeyRelyingParty|null `null` where browsers would refuse
     *                                  passkeys, or the configured domain does not
     *                                  fit the site.
     */
    public function relyingParty(): ?PasskeyRelyingParty;
}
