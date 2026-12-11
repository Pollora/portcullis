<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * Why a change of the second factor policy is not saved.
 */
enum PolicyRefusal: string
{
    /** The setting is decided by the environment or the configuration file. */
    case Locked = 'locked';
    case UnusableValue = 'unusable_value';
    case UnknownRole = 'unknown_role';
    /** It would require a second factor of the person saving, who has none. */
    case WouldRequireYouFirst = 'would_require_you_first';
    /** It turns passkeys off while accounts sign in with passkeys alone. */
    case WouldStrandPasskeyAccounts = 'would_strand_passkey_accounts';
    /** It lowers the protection: the person saving has to prove who they are. */
    case ConfirmationNeeded = 'confirmation_needed';
    case ConfirmationRejected = 'confirmation_rejected';
    case ConfirmationLockedOut = 'confirmation_locked_out';
}
