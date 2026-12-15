<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Port\Out\CodeMethodStorePort;
use Pollora\Portcullis\Port\Out\EmailSendLockPort;
use Pollora\Portcullis\Port\Out\PasskeyDirectoryPort;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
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
final class UserMetaSecondFactorStore implements CodeMethodStorePort, EmailSendLockPort, PasskeyDirectoryPort, PasskeyStorePort, SecondFactorStorePort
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
     * One row per passkey, in JSON, so that each can be changed on its own.
     */
    public const string PASSKEY = '_portcullis_passkey';

    /**
     * Handle authenticators know the account by, base64url.
     */
    public const string PASSKEY_USER = '_portcullis_passkey_user';

    /**
     * The challenge of the passkey ceremony under way, one per account.
     */
    public const string PASSKEY_CHALLENGE = '_portcullis_passkey_challenge';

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
        return $this->totpSecret($userId) !== null || $this->usesEmail($userId) || $this->method($userId) !== null
            || $this->passkeys($userId) !== [];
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

    public function forgetCodeMethod(int $userId): void
    {
        delete_user_meta($userId, self::METHOD);
        delete_user_meta($userId, self::EMAIL);
        delete_user_meta($userId, self::EMAIL_CODE);
        delete_user_meta($userId, self::EMAIL_SENDS);
        delete_user_meta($userId, self::CANDIDATE);
        delete_user_meta($userId, self::SECRET);
        delete_user_meta($userId, self::LAST_STEP);
        $this->forgetTrustedBrowsers($userId);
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
        delete_user_meta($userId, self::PASSKEY);
        delete_user_meta($userId, self::PASSKEY_USER);
        delete_user_meta($userId, self::PASSKEY_CHALLENGE);
    }

    public function savePasskeyChallenge(int $userId, string $challenge): void
    {
        update_user_meta($userId, self::PASSKEY_CHALLENGE, wp_slash($challenge));
    }

    public function passkeyChallenge(int $userId): ?string
    {
        $challenge = get_user_meta($userId, self::PASSKEY_CHALLENGE, true);

        return is_string($challenge) && $challenge !== '' ? $challenge : null;
    }

    public function takePasskeyChallenge(int $userId, string $challenge): bool
    {
        // delete_metadata() reports whether its DELETE removed a row: of two
        // requests holding the same value, the second removes nothing.
        return delete_user_meta($userId, self::PASSKEY_CHALLENGE, wp_slash($challenge));
    }

    public function passkeys(int $userId): array
    {
        return array_values(array_map(static fn (array $row): Passkey => $row[1], $this->passkeyRows($userId)));
    }

    public function passkeyUserHandle(int $userId): string
    {
        $handle = $this->firstPasskeyUserHandle($userId);

        if ($handle !== null) {
            return $handle;
        }

        add_user_meta($userId, self::PASSKEY_USER, Passkey::encode(random_bytes(32)), true);

        // Two requests may both have added one: every later read agrees on the first.
        return $this->firstPasskeyUserHandle($userId) ?? throw StorageException::query('The passkey handle of the account could not be saved.');
    }

    public function userIdForHandle(string $handle): ?int
    {
        if (strlen($handle) !== 32) {
            return null;
        }

        // Two rows for one handle would be a collision of 256 random bits: refused, not chosen between.
        $found = get_users([
            'meta_key' => self::PASSKEY_USER,
            'meta_value' => Passkey::encode($handle),
            'number' => 2,
            'fields' => 'ID',
            'blog_id' => 0,
        ]);

        return count($found) === 1 && is_numeric($found[0]) ? (int) $found[0] : null;
    }

    public function addPasskey(int $userId, Passkey $passkey): bool
    {
        if (array_key_exists(Passkey::encode($passkey->id), $this->passkeyRows($userId))) {
            return false;
        }

        // WordPress unslashes what it is given.
        return add_user_meta($userId, self::PASSKEY, wp_slash($this->passkeyJson($passkey))) !== false;
    }

    public function removePasskey(int $userId, string $id): bool
    {
        $row = $this->passkeyRows($userId)[Passkey::encode($id)] ?? null;

        return $row !== null && delete_user_meta($userId, self::PASSKEY, wp_slash($row[0]));
    }

    public function replacePasskey(int $userId, Passkey $was, Passkey $now): bool
    {
        $row = $this->passkeyRows($userId)[Passkey::encode($was->id)] ?? null;

        if ($row === null || $was->id !== $now->id || $this->passkeyJson($row[1]) !== $this->passkeyJson($was)) {
            return false;
        }

        // The row is matched on its whole value: a change made meanwhile leaves it unmatched.
        return update_user_meta($userId, self::PASSKEY, wp_slash($this->passkeyJson($now)), $row[0]) !== false;
    }

    /**
     * The rows that hold a passkey, by encoded identifier, each with its value as stored.
     *
     * @return array<string, array{string, Passkey}>
     */
    private function passkeyRows(int $userId): array
    {
        $values = get_user_meta($userId, self::PASSKEY, false);
        $rows = [];

        foreach (is_array($values) ? $values : [] as $value) {
            $passkey = is_string($value) ? $this->passkeyFrom($value) : null;

            if ($passkey instanceof Passkey) {
                $rows[Passkey::encode($passkey->id)] ??= [$value, $passkey];
            }
        }

        return $rows;
    }

    private function passkeyJson(Passkey $passkey): string
    {
        return (string) json_encode([
            'id' => Passkey::encode($passkey->id),
            'key' => Passkey::encode($passkey->publicKey),
            'counter' => $passkey->counter,
            'rp' => $passkey->rpId,
            'name' => $passkey->name,
            'created' => $passkey->createdAt,
            'used' => $passkey->usedAt,
            'transports' => $passkey->transports,
            'aaguid' => $passkey->aaguid,
        ] + ($passkey->discoverable === null ? [] : ['discoverable' => $passkey->discoverable]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * A passkey read back, `null` for a row that does not hold one.
     */
    private function passkeyFrom(string $json): ?Passkey
    {
        $row = json_decode($json, true);

        if (! is_array($row)) {
            return null;
        }

        $id = is_string($row['id'] ?? null) ? Passkey::decode($row['id']) : null;
        $key = is_string($row['key'] ?? null) ? Passkey::decode($row['key']) : null;
        $transports = $row['transports'] ?? [];

        if ($id === null || $id === '' || $key === null || $key === '' || ! is_int($row['counter'] ?? null) || ! is_string($row['rp'] ?? null)
            || ! is_string($row['name'] ?? null) || ! is_int($row['created'] ?? null) || ! is_array($transports)
        ) {
            return null;
        }

        return new Passkey(
            $id,
            $key,
            $row['counter'],
            $row['rp'],
            $row['name'],
            $row['created'],
            is_int($row['used'] ?? null) ? $row['used'] : null,
            array_values(array_filter($transports, is_string(...))),
            is_string($row['aaguid'] ?? null) ? $row['aaguid'] : '',
            is_bool($row['discoverable'] ?? null) ? $row['discoverable'] : null,
        );
    }

    private function firstPasskeyUserHandle(int $userId): ?string
    {
        $values = get_user_meta($userId, self::PASSKEY_USER, false);

        foreach (is_array($values) ? $values : [] as $value) {
            $handle = is_string($value) ? Passkey::decode($value) : null;

            if ($handle !== null && strlen($handle) === 32) {
                return $handle;
            }
        }

        return null;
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
