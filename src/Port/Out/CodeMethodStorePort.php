<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Takes away the method that gives codes (an authenticator app, codes by email,
 * a method a plugin added), and leaves the passkeys and the recovery codes.
 *
 * @internal Implemented by the bundled stores. {@see SecondFactorStorePort} is
 *           kept as it was published.
 */
interface CodeMethodStorePort
{
    /**
     * Forgets the key of the app, the codes by email and the added method, with
     * what a setup left half done, and the trusted browsers. Keeps the passkeys
     * and the recovery codes.
     */
    public function forgetCodeMethod(int $userId): void;
}
