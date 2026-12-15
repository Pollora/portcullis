<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Keeps the challenges handed out before anybody is known, each under the hash
 * of a secret the browser holds.
 *
 * Implementations are handed a hash of the token, never the token itself.
 *
 * @internal Implemented by the bundled stores.
 */
interface AnonymousChallengeStorePort
{
    /**
     * @param  string  $value  Opaque to the store.
     */
    public function save(string $key, string $value, int $lifetime): void;

    /**
     * Reads and removes what was kept.
     *
     * @return string|null `null` when nothing is kept, or when another request
     *                     took it first: of two requests answering the same
     *                     challenge, only one gets it.
     */
    public function take(string $key): ?string;
}
