<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * What became of an account protected by the Two Factor plugin.
 */
enum ImportOutcome
{
    case App;
    case Email;
    case AlreadyProtected;
    case BackupCodesOnly;
    case UnreadableKey;
    case UnknownMethod;

    /**
     * Whether the account would lose its protection with the plugin.
     */
    public function isRefusal(): bool
    {
        return in_array($this, [self::BackupCodesOnly, self::UnreadableKey, self::UnknownMethod], true);
    }
}
