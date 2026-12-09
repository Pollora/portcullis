<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Tests\Support\Cookies;

/*
 * Stands in front of PHP's setcookie() for the namespace of the adapters: on the
 * command line no header can be read back.
 */

if (! function_exists('Pollora\Portcullis\Adapter\Out\WordPress\setcookie')) {
    /** @param array<string, mixed> $options */
    function setcookie(string $name, string $value = '', array $options = []): bool
    {
        Cookies::$sent[] = [$name, $value, $options];

        return true;
    }
}
