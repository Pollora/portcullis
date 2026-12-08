<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\EmailSendLockPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use wpdb;

/**
 * Second factors in user meta: they follow the account, across the sites of a
 * network, and leave with it.
 *
 * Both single-use guarantees rest on WordPress changing a row only if it still
 * holds the expected value: the update carries the previous value in its WHERE
 * clause, and a deletion reports whether it removed anything.
 */
final class UserMetaSecondFactorStore implements EmailSendLockPort, SecondFactorStorePort
{
    public const string SECRET = '_portcullis_totp_secret';

    public const string LAST_STEP = '_portcullis_totp_step';

    /**
     * One row per code, so that each can be removed on its own.
     */
    public const string RECOVERY_CODE = '_portcullis_recovery_code';

    public const string CANDIDATE = '_portcullis_totp_candidate';

    public const string GRACE = '_portcullis_grace_started';

    public const string REMINDED = '_portcullis_reminded_at';

    /**
     * Present when the second factor is a code sent by email.
     */
    public const string EMAIL = '_portcullis_email_factor';

    public const string EMAIL_CODE = '_portcullis_email_code';

    public const string EMAIL_SENDS = '_portcullis_email_sends';

    /**
     * Identifier of the added method.
     */
    public const string METHOD = '_portcullis_method';

    /**
     * Fingerprint of the password, then `hash:since` for each browser.
     */
    public const string TRUSTED = '_portcullis_trusted_browsers';

    public function trustedBrowsers(int $userId): array
    {
        $browsers = [];

        foreach (array_slice($this->trusted($userId), 1) as $entry) {
            [$hash, $since] = explode(':', $entry) + [1 => '0'];
            $browsers[$hash] = (int) $since;
        }

        return $browsers;
    }

    public function trustedPassword(int $userId): string
    {
        return $this->trusted($userId)[0] ?? '';
    }

    public function saveTrustedBrowsers(int $userId, array $browsers, string $password): void
    {
        $entries = [$password];

        foreach ($browsers as $hash => $since) {
            $entries[] = $hash.':'.$since;
        }

        update_user_meta($userId, self::TRUSTED, implode(',', $entries));
    }

    public function forgetTrustedBrowsers(int $userId): void
    {
        delete_user_meta($userId, self::TRUSTED);
    }

    public function hasSecondFactor(int $userId): bool
    {
        return $this->totpSecret($userId) !== null || $this->usesEmail($userId) || $this->method($userId) !== null;
    }

    public function usesEmail(int $userId): bool
    {
        return get_user_meta($userId, self::EMAIL, true) === '1';
    }

    public function enableEmail(int $userId): void
    {
        update_user_meta($userId, self::EMAIL, '1');
        delete_user_meta($userId, self::METHOD);
        $this->forgetTrustedBrowsers($userId);
    }

    public function method(int $userId): ?string
    {
        $value = get_user_meta($userId, self::METHOD, true);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function enableMethod(int $userId, string $method): void
    {
        // The new factor first: the account is never left without one.
        update_user_meta($userId, self::METHOD, $method);
        delete_user_meta($userId, self::SECRET);
        delete_user_meta($userId, self::LAST_STEP);
        delete_user_meta($userId, self::EMAIL);
        delete_user_meta($userId, self::EMAIL_CODE);
        $this->forgetTrustedBrowsers($userId);
    }

    public function emailCodeHash(int $userId): ?string
    {
        $value = get_user_meta($userId, self::EMAIL_CODE, true);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function emailCodeSends(int $userId): array
    {
        $value = get_user_meta($userId, self::EMAIL_SENDS, true);

        return is_string($value) && $value !== '' ? array_map(intval(...), explode(',', $value)) : [];
    }

    public function saveEmailCode(int $userId, string $hash, array $sends): void
    {
        update_user_meta($userId, self::EMAIL_SENDS, implode(',', $sends));
        // WordPress unslashes what it is given.
        update_user_meta($userId, self::EMAIL_CODE, wp_slash($hash));
    }

    public function consumeEmailCode(int $userId, string $hash): bool
    {
        return delete_user_meta($userId, self::EMAIL_CODE, wp_slash($hash));
    }

    /**
     * A named lock of MySQL and MariaDB: it leaves with the connection, so a
     * request that dies while sending blocks nobody.
     */
    public function lockEmailSend(int $userId): bool
    {
        // Only a clear "taken" stops the sending: a server without named locks
        // must still deliver the codes people sign in with.
        $free = $this->namedLock('SELECT GET_LOCK(%s, 0)', $userId) !== '0';

        // Meta read before the lock may miss what its last holder saved.
        wp_cache_delete($userId, 'user_meta');

        return $free;
    }

    public function unlockEmailSend(int $userId): void
    {
        $this->namedLock('SELECT RELEASE_LOCK(%s)', $userId);
    }

    public function totpSecret(int $userId): ?string
    {
        $value = get_user_meta($userId, self::SECRET, true);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function saveTotp(int $userId, string $sealedSecret, int $usedStep): void
    {
        update_user_meta($userId, self::LAST_STEP, (string) $usedStep);
        update_user_meta($userId, self::SECRET, $sealedSecret);
        $this->forgetTrustedBrowsers($userId);
        delete_user_meta($userId, self::EMAIL);
        delete_user_meta($userId, self::EMAIL_CODE);
        delete_user_meta($userId, self::METHOD);
    }

    public function lastTotpStep(int $userId): int
    {
        $value = get_user_meta($userId, self::LAST_STEP, true);

        return is_numeric($value) ? (int) $value : 0;
    }

    public function advanceTotpStep(int $userId, int $step): bool
    {
        $previous = $this->lastTotpStep($userId);

        // A previous value of 0 would be ignored by update_user_meta(), which
        // would then overwrite unconditionally.
        if ($previous <= 0 || $step <= $previous) {
            return false;
        }

        return update_user_meta($userId, self::LAST_STEP, (string) $step, (string) $previous) !== false;
    }

    public function recoveryCodeHashes(int $userId): array
    {
        $values = get_user_meta($userId, self::RECOVERY_CODE, false);

        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    public function replaceRecoveryCodes(int $userId, array $hashes): void
    {
        delete_user_meta($userId, self::RECOVERY_CODE);

        foreach ($hashes as $hash) {
            // WordPress unslashes what it is given.
            add_user_meta($userId, self::RECOVERY_CODE, wp_slash($hash));
        }
    }

    public function consumeRecoveryCode(int $userId, string $hash): bool
    {
        return delete_user_meta($userId, self::RECOVERY_CODE, wp_slash($hash));
    }

    public function candidate(int $userId): ?string
    {
        $value = get_user_meta($userId, self::CANDIDATE, true);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function saveCandidate(int $userId, string $sealedSecret): void
    {
        update_user_meta($userId, self::CANDIDATE, $sealedSecret);
    }

    public function dropCandidate(int $userId): void
    {
        delete_user_meta($userId, self::CANDIDATE);
    }

    public function graceStartedAt(int $userId): ?int
    {
        $value = get_user_meta($userId, self::GRACE, true);

        return is_numeric($value) ? (int) $value : null;
    }

    public function startGrace(int $userId, int $now): void
    {
        update_user_meta($userId, self::GRACE, (string) $now);
    }

    public function remindedAt(int $userId): ?int
    {
        $value = get_user_meta($userId, self::REMINDED, true);

        return is_numeric($value) ? (int) $value : null;
    }

    public function markReminded(int $userId, int $now): void
    {
        update_user_meta($userId, self::REMINDED, (string) $now);
    }

    public function forget(int $userId): void
    {
        delete_user_meta($userId, self::REMINDED);
        delete_user_meta($userId, self::METHOD);
        delete_user_meta($userId, self::EMAIL);
        delete_user_meta($userId, self::EMAIL_CODE);
        delete_user_meta($userId, self::EMAIL_SENDS);
        $this->forgetTrustedBrowsers($userId);
        delete_user_meta($userId, self::CANDIDATE);
        delete_user_meta($userId, self::GRACE);
        delete_user_meta($userId, self::SECRET);
        delete_user_meta($userId, self::LAST_STEP);
        delete_user_meta($userId, self::RECOVERY_CODE);
    }

    /**
     * Locks are named across the whole database server: the name carries the
     * database and the prefix, shared by the sites of a network as accounts are.
     */
    private function namedLock(string $query, int $userId): mixed
    {
        global $wpdb;

        if (! $wpdb instanceof wpdb) {
            return null;
        }

        $name = 'portcullis_'.md5((defined('DB_NAME') ? constant('DB_NAME') : '').'|'.$wpdb->base_prefix.'|'.$userId);

        return $wpdb->get_var($wpdb->prepare($query, $name));
    }

    /**
     * @return list<string>
     */
    private function trusted(int $userId): array
    {
        $value = get_user_meta($userId, self::TRUSTED, true);

        return is_string($value) && $value !== '' ? explode(',', $value) : [];
    }
}
