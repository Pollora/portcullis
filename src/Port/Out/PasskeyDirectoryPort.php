<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Finds the account a passkey handle belongs to, for a sign-in in which the
 * account was not named: the authenticator hands the handle back.
 *
 * @internal Implemented by the bundled stores.
 */
interface PasskeyDirectoryPort
{
    /**
     * The account made known to authenticators by this handle, as
     * {@see PasskeyStorePort::passkeyUserHandle()} gave it.
     *
     * @param  string  $handle  The bytes the authenticator returned.
     * @return int|null `null` when no account has it, or when more than one
     *                  would: a handle that does not point at one account
     *                  proves nothing.
     */
    public function userIdForHandle(string $handle): ?int;
}
