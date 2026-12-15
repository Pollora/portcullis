<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\AnonymousChallengeStorePort;

/**
 * Challenges as network-wide transients.
 *
 * A transient lost to a cache flush only means asking the browser again.
 */
final class TransientAnonymousChallengeStore implements AnonymousChallengeStorePort
{
    private const string PREFIX = 'portcullis_challenge_';

    public function save(string $key, string $value, int $lifetime): void
    {
        set_site_transient($this->name($key), $value, $lifetime);
    }

    public function take(string $key): ?string
    {
        $value = get_site_transient($this->name($key));

        // delete_site_transient() says whether its own call removed the row:
        // of two requests that both read the value, only one removes it.
        if (! is_string($value) || ! delete_site_transient($this->name($key))) {
            return null;
        }

        return $value;
    }

    /**
     * Site transient names are limited to 167 characters.
     */
    private function name(string $key): string
    {
        return self::PREFIX.$key;
    }
}
