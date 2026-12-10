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

        public function destroy_all(): void
        {
            Login::$sessions = [];
        }

        public function destroy(string $token): void
        {
            Login::$sessions = array_values(array_diff(Login::$sessions, [$token]));
        }

        /**
         * @return array<string, mixed>|null
         */
        public function get(string $token): ?array
        {
            return in_array($token, Login::$sessions, true) ? Login::$sessionData[$token] ?? [] : null;
        }
    }
}

if (! function_exists('wp_set_auth_cookie')) {
    function wp_set_auth_cookie(int $user_id, bool $remember = false, bool|string $secure = '', string $token = ''): void
    {
        $token = 'session-'.(count(Login::$sessions) + 1);
        Login::$sessions[] = $token;
        $session = apply_filters('attach_session_information', [], $user_id);
        Login::$sessionData[$token] = is_array($session) ? $session : [];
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
        Login::$shown = $wp_error;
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

    function wp_mail(string $to, string $subject, string $message): bool
    {
        Login::$mails[] = ['to' => $to, 'subject' => $subject, 'message' => $message];

        return true;
    }

    function switch_to_user_locale(int $user_id): bool
    {
        Login::$locales[] = $user_id;

        return true;
    }

    function restore_previous_locale(): string
    {
        array_pop(Login::$locales);

        return 'en_US';
    }

    function determine_locale(): string
    {
        return Login::$locale;
    }

    function unload_textdomain(string $domain, bool $reloadable = false): bool
    {
        Login::$textdomains[] = ['unload', $domain, $reloadable];

        return true;
    }

    function load_textdomain(string $domain, string $mofile, ?string $locale = null): bool
    {
        Login::$textdomains[] = ['load', $domain, $mofile];

        return true;
    }

    function is_ssl(): bool
    {
        return Login::$ssl;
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

if (! function_exists('wp_nonce_field')) {
    function wp_nonce_field(string $action, string $name = '_wpnonce', bool $referer = true, bool $display = true): string
    {
        return '<input type="hidden" name="'.$name.'" value="nonce-'.$action.'">';
    }

    function wp_verify_nonce(string $nonce, string $action): int|false
    {
        return $nonce === 'nonce-'.$action ? 1 : false;
    }

    function wp_hash(string $data, string $scheme = 'auth'): string
    {
        return hash_hmac('sha256', $data, $scheme);
    }

    function wp_get_current_user(): WP_User
    {
        return Wp::$usersById[Login::$currentUser] ?? new WP_User;
    }

    function wp_get_session_token(): string
    {
        return Login::$sessionToken;
    }
}

if (! function_exists('wp_date')) {
    function wp_date(string $format, ?int $timestamp = null): string
    {
        return gmdate($format, $timestamp ?? time());
    }
}

if (! function_exists('wp_destroy_other_sessions')) {
    function wp_destroy_other_sessions(): void
    {
        Login::$sessions = ['current'];
    }

    function is_super_admin(int $user_id = 0): bool
    {
        return $user_id === 1;
    }

    function _n(string $single, string $plural, int $number, string $domain = 'default'): string
    {
        return $number === 1 ? $single : $plural;
    }
}
