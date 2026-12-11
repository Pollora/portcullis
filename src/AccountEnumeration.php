<?php

declare(strict_types=1);

namespace Pollora\Portcullis;

/**
 * What other code may ask about the account enumeration protection, without
 * changing anything.
 *
 * Another package that closes the same doors (the REST users routes, the users
 * sitemap, the author of oEmbed) can ask here whether this package already does,
 * instead of reading its settings: the answer follows the kill switch, the
 * `PORTCULLIS_HIDE_ACCOUNTS` setting and any settings passed to
 * {@see Portcullis::boot()}.
 */
final class AccountEnumeration
{
    private static bool $protected = false;

    /**
     * @internal Called by {@see Portcullis::boot()}.
     */
    public static function answer(bool $protected): void
    {
        self::$protected = $protected;
    }

    /**
     * Whether visitors are kept from listing the accounts of the site. False
     * when the package is not booted, is switched off, or the protection is.
     */
    public static function isProtected(): bool
    {
        return self::$protected;
    }
}
