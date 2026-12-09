<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

/**
 * State behind `cookie-fakes.php`.
 */
final class Cookies
{
    /** @var list<array{string, string, array<string, mixed>}> */
    public static array $sent = [];
}
