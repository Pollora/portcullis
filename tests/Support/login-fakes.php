<?php

declare(strict_types=1);

/*
 * Stand-ins for what a sign-on goes through. wp_set_auth_cookie() keeps the
 * order of core: a session is created, the actions fire, then the filter decides
 * whether the browser gets the cookie.
 */

use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\Wp;

if (! class_exists('WP_Session_Tokens')) {
    class WP_Session_Tokens
    {
        public static function get_instance(int $user_id): self
        {
            return new self;
        }

        public function destroy(string $token): void
        {
            Login::$sessions = array_values(array_diff(Login::$sessions, [$token]));
        }
    }
}

if (! function_exists('wp_set_auth_cookie')) {
    function wp_set_auth_cookie(int $user_id, bool $remember = false, bool|string $secure = '', string $token = ''): void
    {
        $token = 'session-'.(count(Login::$sessions) + 1);
        Login::$sessions[] = $token;
        $expire = $remember ? 1_900_000_000 : 0;

        do_action('set_auth_cookie', 'cookie', $expire, $expire, $user_id, 'auth', $token);

        if (! apply_filters('send_auth_cookies', true, $expire, $expire, $user_id, 'auth', $token)) {
            return;
        }

        Login::$cookies[] = [$user_id, $remember];
    }

    function wp_set_current_user(int $id): void
    {
        Login::$currentUser = $id;
    }

    function get_current_user_id(): int
    {
        return Login::$currentUser;
    }

    function wp_doing_ajax(): bool
    {
        return Login::$ajax;
    }

    function wp_get_raw_referer(): string|false
    {
        return Login::$referer;
    }

    function wp_unslash(string $value): string
    {
        return stripslashes($value);
    }

    function wp_validate_redirect(string $location, string $fallback_url = ''): string
    {
        return str_starts_with($location, Wp::$home) ? $location : $fallback_url;
    }

    function user_can(WP_User $user, string $capability): bool
    {
        return in_array($user->user_login, $capability === 'edit_posts' ? Login::$editors : Login::$readers, true);
    }

    function wp_login_url(string $redirect = '', bool $force_reauth = false): string
    {
        $url = apply_filters('login_url', site_url('wp-login.php', 'login'), $redirect, $force_reauth);

        return is_string($url) ? $url : '';
    }

    function login_header(?string $title = null, string $message = '', ?WP_Error $wp_error = null): void
    {
        Login::$screens[] = [(string) $title, $message, $wp_error?->get_error_codes() ?? []];
    }

    function login_footer(string $input_id = ''): void {}

    function get_bloginfo(string $show = '', string $filter = 'raw'): string
    {
        return 'Bee &amp; Co';
    }

    function wp_specialchars_decode(string $text, int|string $quote_style = ENT_NOQUOTES): string
    {
        return htmlspecialchars_decode($text, ENT_QUOTES);
    }

    function is_ssl(): bool
    {
        return true;
    }

    function esc_url(string $url): string
    {
        return htmlspecialchars($url, ENT_QUOTES);
    }

    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }

    function esc_attr__(string $text, string $domain = 'default'): string
    {
        return esc_attr($text);
    }
}
