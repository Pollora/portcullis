<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use WP_User;

/**
 * Roles across the sites of an installation.
 *
 * One sign-on opens a session on every site of a network, so whatever is said of
 * an account — at sign-on or on the settings screen — has to be read from all of
 * them. A single site answers with its own.
 */
final class Network
{
    /**
     * Roles the policy is matched against. A super administrator may hold none,
     * and is an administrator all the same.
     *
     * @return list<string>
     */
    public static function rolesOf(WP_User $user): array
    {
        $roles = array_values(array_filter((array) $user->roles, is_string(...)));

        if (! is_multisite()) {
            return $roles;
        }

        global $wpdb;

        // Archived or closed sites count too: they can be opened again.
        foreach (get_blogs_of_user($user->ID, true) as $site) {
            $held = get_user_meta($user->ID, $wpdb->get_blog_prefix((int) $site->userblog_id).'capabilities', true);

            foreach (is_array($held) ? array_keys(array_filter($held)) : [] as $role) {
                $roles[] = (string) $role;
            }
        }

        if (is_super_admin($user->ID)) {
            $roles[] = 'administrator';
        }

        return array_values(array_unique($roles));
    }

    /**
     * Names of the roles that exist somewhere, by slug. The current site names
     * those several sites share.
     *
     * @return array<string, string>
     */
    public static function roleNames(): array
    {
        $names = [];

        foreach (wp_roles()->get_names() as $slug => $name) {
            $names[(string) $slug] = (string) $name;
        }

        if (! is_multisite()) {
            return $names;
        }

        global $wpdb;

        foreach (self::sites() as $site) {
            $roles = get_blog_option($site, $wpdb->get_blog_prefix($site).'user_roles');

            foreach (is_array($roles) ? $roles : [] as $slug => $role) {
                if (is_array($role) && is_string($role['name'] ?? null)) {
                    $names += [(string) $slug => $role['name']];
                }
            }
        }

        return $names;
    }

    /**
     * Matches the accounts of a network holding one of these roles on any site,
     * the way WordPress matches those of one site.
     *
     * @param  list<string>  $roles
     * @return array<int|string, mixed> A meta query.
     */
    public static function holding(array $roles): array
    {
        global $wpdb;

        $clauses = ['relation' => 'OR'];

        foreach (self::sites() as $site) {
            foreach ($roles as $role) {
                $clauses[] = ['key' => $wpdb->get_blog_prefix($site).'capabilities', 'value' => '"'.$role.'"', 'compare' => 'LIKE'];
            }
        }

        return $clauses;
    }

    /**
     * @return list<int>
     */
    private static function sites(): array
    {
        // 0 lifts the default limit of a hundred.
        return array_values(array_map(intval(...), (array) get_sites(['fields' => 'ids', 'number' => 0])));
    }
}
