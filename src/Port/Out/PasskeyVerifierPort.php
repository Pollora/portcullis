<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyCeremony;

/**
 * Checks what an authenticator answered, signatures included.
 *
 * Every answer that cannot be checked is refused: a malformed one, a wrong
 * challenge, origin or domain, a person not verified, a bad signature.
 *
 * @internal
 */
interface PasskeyVerifierPort
{
    /**
     * Whether answers can be checked here: the WebAuthn library is installed.
     */
    public function isAvailable(): bool;

    /**
     * The new key an answer to {@see PasskeyCeremony::creationOptions()} brings,
     * `null` when it is refused. Its name and date are left for the caller.
     *
     * @param  string  $answer  The credential the browser returned, in JSON.
     */
    public function register(string $answer, PasskeyCeremony $ceremony, string $userHandle): ?Passkey;

    /**
     * The counter an answer to {@see PasskeyCeremony::requestOptions()} reports,
     * `null` when it does not prove the account with that key.
     *
     * @param  string  $answer  The assertion the browser returned, in JSON.
     */
    public function verify(string $answer, PasskeyCeremony $ceremony, Passkey $key, string $userHandle): ?int;
}
