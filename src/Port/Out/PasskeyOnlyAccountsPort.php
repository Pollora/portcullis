<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Finds the accounts protected by passkeys alone: passkeys, and no method that
 * gives codes. Without passkeys, only a recovery code gets them in.
 *
 * @internal Implemented by the bundled adapter. {@see AccountDirectoryPort} is
 *           kept as it was published.
 */
interface PasskeyOnlyAccountsPort
{
    /**
     * @param  int  $limit  At most this many.
     * @return list<string> Their logins, in order.
     */
    public function passkeyOnlyLogins(int $limit): array;

    public function countPasskeyOnly(): int;
}
