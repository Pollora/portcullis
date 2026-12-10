<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use Pollora\Portcullis\Adapter\In\WordPress\Account;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use WP_User;

/**
 * What the settings screen asks before a sensitive change: a code from who has a
 * second factor, the password from who has none, both under the limit of wrong
 * answers of the second factor.
 *
 * A session alone is not enough: it may have been taken over.
 */
final class IdentityProof
{
    public function __construct(
        private readonly SettingsView $view,
        private readonly ?VerifySecondFactor $verify = null,
        private readonly ?EmailCodes $emails = null,
    ) {}

    /**
     * Why the proof is not accepted, `null` when it is.
     */
    public function refusal(WP_User $user, string $proof): ?PolicyRefusal
    {
        // With nowhere to count the wrong answers, nothing is accepted.
        if (! $this->verify instanceof VerifySecondFactor) {
            return PolicyRefusal::ConfirmationNeeded;
        }

        // The code to type has to reach them first. A code that still works is not replaced.
        if ($this->view->usesEmail($user) && ! $this->verify->isLockedOut($user->ID)) {
            $this->emails?->send($user->ID);
        }

        if (! $this->verify->isLockedOut($user->ID)) {
            $this->view->addedMethod($user)?->prompt($user->ID, false);
        }

        if ($proof === '') {
            return PolicyRefusal::ConfirmationNeeded;
        }

        try {
            $outcome = $this->view->hasOwnFactor($user)
                ? $this->verify->verify($user->ID, $proof)
                // Slashed, as WordPress compares the passwords posted to the login screen.
                : $this->verify->counted($user->ID, static fn (): bool => wp_check_password(wp_slash($proof), Account::passwordHash($user), $user->ID));
        } catch (MissingEncryptionKeyException|UndecryptableSecretException) {
            $outcome = SecondFactorOutcome::Rejected;
        }

        return match ($outcome) {
            SecondFactorOutcome::Passed => null,
            SecondFactorOutcome::Rejected => PolicyRefusal::ConfirmationRejected,
            SecondFactorOutcome::LockedOut => PolicyRefusal::ConfirmationLockedOut,
        };
    }
}
