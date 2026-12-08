<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Keeps the second factor of each account.
 *
 * Implementations store opaque values: keys arrive encrypted and recovery codes
 * hashed. What they own is atomicity, on the two operations that make a code
 * single-use.
 */
interface SecondFactorStorePort
{
    /**
     * Whether the account is asked for a second factor, of whichever kind.
     */
    public function hasSecondFactor(int $userId): bool;

    /**
     * Whether the second factor of the account is a code sent by email.
     */
    public function usesEmail(int $userId): bool;

    public function enableEmail(int $userId): void;

    /**
     * Hash of the code last sent, `null` when none can be used.
     */
    public function emailCodeHash(int $userId): ?string;

    /**
     * When codes were last sent, as saved with the latest one.
     *
     * @return list<int>
     */
    public function emailCodeSends(int $userId): array;

    /**
     * @param  list<int>  $sends  Timestamps, this sending included.
     */
    public function saveEmailCode(int $userId, string $hash, array $sends): void;

    /**
     * Uses up the code sent, atomically.
     *
     * @return bool Whether this call is the one that removed it.
     */
    public function consumeEmailCode(int $userId, string $hash): bool;

    /**
     * Identifier of the added method the account uses, `null` when it uses none.
     * It stays so when the method is no longer registered.
     */
    public function method(int $userId): ?string;

    /**
     * Makes an added method the second factor, in place of any other.
     */
    public function enableMethod(int $userId, string $method): void;

    /**
     * The encrypted authenticator key, `null` when the account has none.
     */
    public function totpSecret(int $userId): ?string;

    /**
     * Keeps a new authenticator key, with the period of the code that proved it.
     * It replaces codes by email, or an added method, when the account used them.
     */
    public function saveTotp(int $userId, string $sealedSecret, int $usedStep): void;

    /**
     * Period of the last code accepted, 0 when the account has no authenticator.
     */
    public function lastTotpStep(int $userId): int;

    /**
     * Records that the code of a period was used, atomically.
     *
     * @return bool `false` when that period, or a later one, was already used —
     *              including by a request running at the same time.
     */
    public function advanceTotpStep(int $userId, int $step): bool;

    /**
     * Hashes of the recovery codes not used yet.
     *
     * @return list<string>
     */
    public function recoveryCodeHashes(int $userId): array;

    /**
     * Replaces the whole set of recovery codes.
     *
     * @param  list<string>  $hashes
     */
    public function replaceRecoveryCodes(int $userId, array $hashes): void;

    /**
     * Uses up one recovery code, atomically.
     *
     * @return bool Whether this call is the one that removed it.
     */
    public function consumeRecoveryCode(int $userId, string $hash): bool;

    /**
     * The encrypted key an account is setting up and has not proven yet.
     */
    public function candidate(int $userId): ?string;

    public function saveCandidate(int $userId, string $sealedSecret): void;

    public function dropCandidate(int $userId): void;

    /**
     * When the account was first asked to set a second factor up, `null` if never.
     */
    public function graceStartedAt(int $userId): ?int;

    public function startGrace(int $userId, int $now): void;

    /**
     * When the account was last reminded to set a second factor up, `null` if never.
     */
    public function remindedAt(int $userId): ?int;

    public function markReminded(int $userId, int $now): void;

    /**
     * Browsers trusted by the account: hash of their token, and since when.
     *
     * @return array<string, int>
     */
    public function trustedBrowsers(int $userId): array;

    /**
     * Fingerprint of the password they were trusted under, empty when none is.
     */
    public function trustedPassword(int $userId): string;

    /**
     * @param  array<string, int>  $browsers
     */
    public function saveTrustedBrowsers(int $userId, array $browsers, string $password): void;

    /**
     * A new second factor, and {@see forget()}, do it too.
     */
    public function forgetTrustedBrowsers(int $userId): void;

    /**
     * Forgets everything about the account.
     */
    public function forget(int $userId): void;
}
