<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

/**
 * State behind `user-meta-fakes.php`.
 */
final class UserMeta
{
    /** @var array<int, array<string, list<mixed>>> Strings, or arrays as WordPress unserialises them. */
    public static array $rows = [];

    /** @var (\Closure(): void)|null Runs inside update_user_meta(), to play a concurrent request. */
    public static ?\Closure $beforeUpdate = null;

    /** @var list<array{int|string, string}> Calls of wp_cache_delete(). */
    public static array $cacheDropped = [];

    public static function reset(): void
    {
        self::$rows = [];
        self::$beforeUpdate = null;
        self::$cacheDropped = [];
    }
}
