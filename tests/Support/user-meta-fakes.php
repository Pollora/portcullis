<?php

declare(strict_types=1);

/*
 * User meta and password hashing, with the behaviours of core the second factor
 * store relies on: values are unslashed on the way in, update_user_meta() only
 * changes the rows still holding `$prev_value` (and ignores an empty one), and
 * delete_user_meta() says whether it removed anything.
 */

use Pollora\Portcullis\Tests\Support\UserMeta;

if (! function_exists('wp_slash')) {
    function wp_slash(mixed $value): mixed
    {
        return is_string($value) ? addslashes($value) : $value;
    }
}

if (! function_exists('get_user_meta')) {
    function get_user_meta(int $user_id, string $key = '', bool $single = false): mixed
    {
        $values = UserMeta::$rows[$user_id][$key] ?? [];

        return $single ? ($values[0] ?? '') : $values;
    }
}

if (! function_exists('wp_cache_delete')) {
    function wp_cache_delete(int|string $key, string $group = ''): bool
    {
        UserMeta::$cacheDropped[] = [$key, $group];

        return true;
    }
}

if (! function_exists('add_user_meta')) {
    function add_user_meta(int $user_id, string $meta_key, string $meta_value, bool $unique = false): int|false
    {
        if ($unique && (UserMeta::$rows[$user_id][$meta_key] ?? []) !== []) {
            return false;
        }

        UserMeta::$rows[$user_id][$meta_key][] = stripslashes($meta_value);

        return 1;
    }
}

if (! function_exists('update_user_meta')) {
    function update_user_meta(int $user_id, string $meta_key, string $meta_value, string $prev_value = ''): int|bool
    {
        $values = UserMeta::$rows[$user_id][$meta_key] ?? [];
        $value = stripslashes($meta_value);

        if ($values === []) {
            return add_user_meta($user_id, $meta_key, $meta_value);
        }

        if (UserMeta::$beforeUpdate !== null) {
            (UserMeta::$beforeUpdate)();
            $values = UserMeta::$rows[$user_id][$meta_key] ?? [];
        }

        if (! empty($prev_value)) {
            if (! in_array($prev_value, $values, true)) {
                return false;
            }

            // Only the rows holding the previous value change.
            UserMeta::$rows[$user_id][$meta_key] = array_map(static fn (mixed $stored): mixed => $stored === $prev_value ? $value : $stored, $values);

            return true;
        }

        if ($values === [$value]) {
            return false;
        }

        UserMeta::$rows[$user_id][$meta_key] = [$value];

        return true;
    }
}

if (! function_exists('get_users')) {
    /**
     * The accounts with a row of `meta_key` holding `meta_value`, by ID, as core
     * answers for `fields => 'ID'`: IDs as strings.
     *
     * @param  array<string, mixed>  $args
     * @return list<string>
     */
    function get_users(array $args = []): array
    {
        $found = [];
        $metaKey = is_string($args['meta_key'] ?? null) ? $args['meta_key'] : '';

        foreach (UserMeta::$rows as $userId => $keys) {
            if (in_array($args['meta_value'] ?? null, $keys[$metaKey] ?? [], true)) {
                $found[] = (string) $userId;
            }
        }

        sort($found, SORT_NUMERIC);

        return array_slice($found, 0, is_int($args['number'] ?? null) ? $args['number'] : null);
    }
}

if (! function_exists('delete_user_meta')) {
    function delete_user_meta(int $user_id, string $meta_key, string $meta_value = ''): bool
    {
        $values = UserMeta::$rows[$user_id][$meta_key] ?? [];
        $kept = $meta_value === '' ? [] : array_values(array_filter($values, static fn (mixed $stored): bool => $stored !== stripslashes($meta_value)));

        UserMeta::$rows[$user_id][$meta_key] = $kept;

        return count($kept) < count($values);
    }
}

if (! function_exists('wp_hash_password')) {
    function wp_hash_password(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
    }
}

if (! function_exists('wp_check_password')) {
    function wp_check_password(string $password, string $hash, int|string $user_id = ''): bool
    {
        return password_verify($password, $hash);
    }
}
