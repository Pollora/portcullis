<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

/**
 * State behind the sign-on stubs of `login-fakes.php`.
 */
final class Login
{
    public static int $currentUser = 0;

    public static bool $ajax = false;

    public static string|false $referer = false;

    /** @var list<array{int, bool}> Sessions whose cookie reached the browser. */
    public static array $cookies = [];

    /** @var list<string> Session tokens that still exist. */
    public static array $sessions = [];

    /** @var array<string, array<string, mixed>> What `attach_session_information` stored with each session, by token. */
    public static array $sessionData = [];

    /** Token of the session the request carries. */
    public static string $sessionToken = 'token-of-this-session';

    /** @var list<array{string, string, list<string>}> Screens drawn: title, message, error codes. */
    public static array $screens = [];

    /** Errors and messages the last screen showed. */
    public static ?\WP_Error $shown = null;

    /** @var list<string> */
    public static array $editors = [];

    /** @var list<string> */
    public static array $readers = [];

    /** @var list<array{to: string, subject: string, message: string}> */
    public static array $mails = [];

    /** @var list<int> Users whose locale is currently switched to. */
    public static array $locales = [];

    public static string $locale = 'en_US';

    /** @var list<array{string, string, string|bool}> */
    public static array $textdomains = [];

    public static bool $ssl = true;

    public static function reset(): void
    {
        self::$ssl = true;

        self::$locale = 'en_US';
        self::$textdomains = [];
        self::$mails = [];
        self::$locales = [];
        self::$currentUser = 0;
        self::$ajax = false;
        self::$referer = false;
        self::$cookies = [];
        self::$sessions = [];
        self::$sessionData = [];
        self::$sessionToken = 'token-of-this-session';
        self::$screens = [];
        self::$shown = null;
        self::$editors = [];
        self::$readers = [];

        unset($GLOBALS['interim_login']);
    }
}
