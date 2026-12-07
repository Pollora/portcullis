<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

/**
 * State behind the administration stubs of `admin-fakes.php`.
 */
final class Admin
{
    /** @var array<string, string> */
    public static array $roles = [];

    /** @var array<string, list<array<string, mixed>>> */
    public static array $routes = [];

    /** @var list<array<int, mixed>> */
    public static array $pages = [];

    /** @var list<array<int, mixed>> */
    public static array $assets = [];

    /** @var list<array<string, mixed>> */
    public static array $userQueries = [];

    public static ?string $applicationPassword = null;

    public static bool $rtl = false;

    public static function reset(): void
    {
        self::$roles = ['administrator' => 'Administrator', 'editor' => 'Editor'];
        self::$routes = [];
        self::$pages = [];
        self::$assets = [];
        self::$userQueries = [];
        self::$applicationPassword = null;
        self::$rtl = false;
    }
}
