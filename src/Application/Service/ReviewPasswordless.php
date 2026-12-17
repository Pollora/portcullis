<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\PasswordlessProblem;
use Pollora\Portcullis\Port\Out\PasskeyRelyingPartyPort;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;

/**
 * Tells what keeps signing in with a passkey alone from working, once it is on.
 *
 * Nothing is wrong while it is off: a site that never asked for it is not told.
 */
final readonly class ReviewPasswordless
{
    public function __construct(
        private ResolveTwoFactorPolicy $policy,
        private ?PasskeyVerifierPort $verifier = null,
        private ?PasskeyRelyingPartyPort $relyingParty = null,
    ) {}

    /**
     * @return list<PasswordlessProblem> Empty when it is off, or works.
     */
    public function problems(): array
    {
        $resolved = $this->policy->resolve();

        if (! $resolved->passwordless) {
            return [];
        }

        if (! $resolved->policy->enabled) {
            return [PasswordlessProblem::SecondFactorOff];
        }

        if (! $resolved->policy->passkeys) {
            return [PasswordlessProblem::PasskeysNotAllowed];
        }

        if ($this->verifier instanceof PasskeyVerifierPort && ! $this->verifier->isAvailable()) {
            return [PasswordlessProblem::LibraryMissing];
        }

        if ($this->relyingParty instanceof PasskeyRelyingPartyPort && ! $this->relyingParty->relyingParty() instanceof PasskeyRelyingParty) {
            return [PasswordlessProblem::NoSecureDomain];
        }

        return [];
    }
}
