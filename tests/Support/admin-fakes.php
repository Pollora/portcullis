<?php

declare(strict_types=1);

use Pollora\Portcullis\Tests\Support\Admin;
use Pollora\Portcullis\Tests\Support\ResponseSent;
use Pollora\Portcullis\Tests\Support\Wp;

if (! class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        /** @var array<string, mixed> */
        public array $query = [];

        private string $body = '';

        public function __construct(public string $method = '', public string $route = '') {}

        public function set_body(string $data): void
        {
            $this->body = $data;
        }

        /** @param array<string, mixed> $params */
        public function set_query_params(array $params): void
        {
            $this->query = $params;
        }

        public function get_json_params(): mixed
        {
            return json_decode($this->body, true);
        }
    }
}

if (! class_exists('WP_User_Query')) {
    /**
     * Looks through {@see Wp::$usersById}, reading `meta_query` the way WordPress does.
     */
    class WP_User_Query
    {
        /** @param array<string, mixed> $query */
        public function __construct(private readonly array $query)
        {
            Admin::$userQueries[] = $query;
        }

        public function get_total(): int
        {
            return count($this->matching());
        }

        /** @return list<WP_User|string> */
        public function get_results(): array
        {
            $users = $this->matching();

            if (($this->query['fields'] ?? null) === 'ID') {
                // WordPress gives the identifiers as strings.
                return array_map(static fn (WP_User $user): string => (string) $user->ID, $users);
            }

            usort($users, static fn (WP_User $a, WP_User $b): int => $a->user_login <=> $b->user_login);
            $number = $this->query['number'] ?? null;

            return array_slice($users, 0, is_int($number) && $number >= 0 ? $number : null);
        }

        /** @return list<WP_User> */
        private function matching(): array
        {
            $roles = $this->query['role__in'] ?? null;
            $logins = $this->query['login__in'] ?? null;
            $meta = $this->query['meta_query'] ?? [];

            // As WordPress does: without a site, the roles filter nothing.
            if (($this->query['blog_id'] ?? null) === 0) {
                $roles = null;
            }

            return array_values(array_filter(Wp::$usersById, fn (WP_User $user): bool => (! is_array($roles)
                    || array_filter($roles, static fn (mixed $role): bool => in_array($role, $user->roles, true)) !== [])
                && (! is_array($logins) || in_array($user->user_login, $logins, true))
                && (! is_array($meta) || $meta === [] || $this->satisfies($user->ID, $meta))));
        }

        /** @param array<mixed> $clause */
        private function satisfies(int $user, array $clause): bool
        {
            $key = $clause['key'] ?? null;

            if (is_string($key)) {
                $value = get_user_meta($user, $key, true);

                return match ($clause['compare'] ?? '=') {
                    'NOT EXISTS' => $value === '',
                    'EXISTS' => $value !== '',
                    '<=' => is_numeric($value) && $value <= $clause['value'],
                    'LIKE' => $value !== '' && is_string($clause['value']) && str_contains(serialize($value), $clause['value']),
                    default => $value === $clause['value'],
                };
            }

            $any = ($clause['relation'] ?? 'AND') === 'OR';

            foreach ($clause as $part) {
                if (is_array($part) && $this->satisfies($user, $part) === $any) {
                    return $any;
                }
            }

            return ! $any;
        }
    }
}

if (! class_exists('WP_Roles')) {
    class WP_Roles
    {
        /** @return array<string, string> */
        public function get_names(): array
        {
            return Admin::$roles;
        }
    }
}

if (! function_exists('wp_roles')) {
    /** @param array<string, mixed> $args */
    function wp_die(string $message = '', string $title = '', array $args = []): never
    {
        $status = $args['response'] ?? null;

        throw new ResponseSent($message.' '.(is_int($status) ? $status : ''));
    }

    function wp_roles(): WP_Roles
    {
        return new WP_Roles;
    }

    function translate_user_role(string $name): string
    {
        return $name;
    }

    /** @param list<array<string, mixed>> $args */
    function register_rest_route(string $namespace, string $route, array $args): bool
    {
        Admin::$routes[$namespace.$route] = $args;

        return true;
    }

    function rest_get_authenticated_app_password(): ?string
    {
        return Admin::$applicationPassword;
    }

    function add_submenu_page(string $parent, string $title, string $menu, string $capability, string $slug, callable $callback): string|false
    {
        Admin::$pages[] = [$parent, $title, $menu, $capability, $slug];

        return $slug === '' ? false : 'settings_page_'.$slug;
    }

    /** @param list<string> $dependencies */
    function wp_enqueue_script(string $handle, string $source, array $dependencies, string $version, bool $footer): void
    {
        Admin::$assets[] = ['script', $handle, $source, $dependencies, $version, $footer];
    }

    /** @param list<string> $dependencies */
    function wp_enqueue_style(string $handle, string $source, array $dependencies, string $version): void
    {
        Admin::$assets[] = ['style', $handle, $source, $dependencies, $version];
    }

    function wp_add_inline_script(string $handle, string $code, string $position): bool
    {
        Admin::$assets[] = ['inline', $handle, $code, $position];

        return true;
    }

    function wp_json_encode(mixed $value, int $flags = 0): string|false
    {
        return json_encode($value, $flags);
    }

    function is_rtl(): bool
    {
        return Admin::$rtl;
    }

    function network_admin_url(string $path = ''): string
    {
        return 'https://example.test/wp/wp-admin/network/'.$path;
    }

    /** @param array<string, string> $args */
    function add_query_arg(array $args, string $url): string
    {
        return $url.'?'.http_build_query($args);
    }

    function update_site_option(string $option, mixed $value): bool
    {
        return update_option($option, $value);
    }
}
