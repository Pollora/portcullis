<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Port\Out\CodeMethodStorePort;
use Pollora\Portcullis\Port\Out\EmailSendLockPort;
use Pollora\Portcullis\Port\Out\PasskeyDirectoryPort;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * Reference implementation of the second factor store.
 */
final class InMemorySecondFactorStore implements CodeMethodStorePort, EmailSendLockPort, PasskeyDirectoryPort, PasskeyStorePort, SecondFactorStorePort
{
    /** @var array<int, array{string, int}> */
    private array $totp = [];

    /** @var array<int, list<string>> */
    private array $codes = [];

    /** @var array<int, string> */
    private array $candidates = [];

    /** @var array<int, int> */
    private array $grace = [];

    /** @var array<int, int> */
    private array $reminded = [];

    /** @var array<int, true> */
    private array $email = [];

    /** @var array<int, string> */
    private array $emailCodes = [];

    /** @var array<int, true> */
    private array $sending = [];

    /** @var array<int, array<string, Passkey>> */
    private array $passkeys = [];

    /** @var array<int, string> */
    private array $handles = [];

    /** @var array<int, string> */
    private array $challenges = [];

    /** @var array<int, list<int>> */
    private array $emailSends = [];

    /** @var array<int, array{array<string, int>, string}> */
    private array $trusted = [];

    /** @var array<int, string> */
    private array $methods = [];

    public function method(int $userId): ?string
    {
        return $this->methods[$userId] ?? null;
    }

    public function enableMethod(int $userId, string $method): void
    {
        $this->methods[$userId] = $method;
        unset($this->totp[$userId], $this->email[$userId], $this->emailCodes[$userId], $this->trusted[$userId]);
    }

    public function hasSecondFactor(int $userId): bool
    {
        return isset($this->totp[$userId]) || isset($this->email[$userId]) || isset($this->methods[$userId])
            || ($this->passkeys[$userId] ?? []) !== [];
    }

    public function usesEmail(int $userId): bool
    {
        return isset($this->email[$userId]);
    }

    public function enableEmail(int $userId): void
    {
        $this->email[$userId] = true;
        unset($this->methods[$userId], $this->trusted[$userId]);
    }

    public function emailCodeHash(int $userId): ?string
    {
        return $this->emailCodes[$userId] ?? null;
    }

    public function emailCodeSends(int $userId): array
    {
        return $this->emailSends[$userId] ?? [];
    }

    public function saveEmailCode(int $userId, string $hash, array $sends): void
    {
        $this->emailCodes[$userId] = $hash;
        $this->emailSends[$userId] = $sends;
    }

    public function lockEmailSend(int $userId): bool
    {
        if (isset($this->sending[$userId])) {
            return false;
        }

        return $this->sending[$userId] = true;
    }

    public function unlockEmailSend(int $userId): void
    {
        unset($this->sending[$userId]);
    }

    public function consumeEmailCode(int $userId, string $hash): bool
    {
        if (($this->emailCodes[$userId] ?? null) !== $hash) {
            return false;
        }

        unset($this->emailCodes[$userId]);

        return true;
    }

    public function trustedBrowsers(int $userId): array
    {
        return $this->trusted[$userId][0] ?? [];
    }

    public function trustedPassword(int $userId): string
    {
        return $this->trusted[$userId][1] ?? '';
    }

    public function saveTrustedBrowsers(int $userId, array $browsers, string $password): void
    {
        $this->trusted[$userId] = [$browsers, $password];
    }

    public function forgetTrustedBrowsers(int $userId): void
    {
        unset($this->trusted[$userId]);
    }

    public function candidate(int $userId): ?string
    {
        return $this->candidates[$userId] ?? null;
    }

    public function saveCandidate(int $userId, string $sealedSecret): void
    {
        $this->candidates[$userId] = $sealedSecret;
    }

    public function dropCandidate(int $userId): void
    {
        unset($this->candidates[$userId]);
    }

    public function remindedAt(int $userId): ?int
    {
        return $this->reminded[$userId] ?? null;
    }

    public function markReminded(int $userId, int $now): void
    {
        $this->reminded[$userId] = $now;
    }

    public function graceStartedAt(int $userId): ?int
    {
        return $this->grace[$userId] ?? null;
    }

    public function startGrace(int $userId, int $now): void
    {
        $this->grace[$userId] = $now;
    }

    public function totpSecret(int $userId): ?string
    {
        return $this->totp[$userId][0] ?? null;
    }

    public function saveTotp(int $userId, string $sealedSecret, int $usedStep): void
    {
        $this->totp[$userId] = [$sealedSecret, $usedStep];
        unset($this->methods[$userId], $this->email[$userId], $this->emailCodes[$userId], $this->trusted[$userId]);
    }

    public function lastTotpStep(int $userId): int
    {
        return $this->totp[$userId][1] ?? 0;
    }

    public function advanceTotpStep(int $userId, int $step): bool
    {
        if (! isset($this->totp[$userId]) || $step <= $this->totp[$userId][1]) {
            return false;
        }

        $this->totp[$userId][1] = $step;

        return true;
    }

    public function recoveryCodeHashes(int $userId): array
    {
        return $this->codes[$userId] ?? [];
    }

    public function replaceRecoveryCodes(int $userId, array $hashes): void
    {
        $this->codes[$userId] = $hashes;
    }

    public function consumeRecoveryCode(int $userId, string $hash): bool
    {
        $left = array_values(array_diff($this->recoveryCodeHashes($userId), [$hash]));
        $removed = count($left) < count($this->recoveryCodeHashes($userId));
        $this->codes[$userId] = $left;

        return $removed;
    }

    public function forgetCodeMethod(int $userId): void
    {
        unset($this->methods[$userId], $this->email[$userId], $this->emailCodes[$userId], $this->emailSends[$userId]);
        unset($this->candidates[$userId], $this->totp[$userId], $this->trusted[$userId]);
    }

    public function forget(int $userId): void
    {
        unset($this->candidates[$userId], $this->grace[$userId], $this->reminded[$userId]);
        unset($this->totp[$userId], $this->codes[$userId], $this->methods[$userId]);
        unset($this->email[$userId], $this->emailCodes[$userId], $this->emailSends[$userId], $this->trusted[$userId]);
        unset($this->passkeys[$userId], $this->handles[$userId], $this->challenges[$userId]);
    }

    public function passkeys(int $userId): array
    {
        return array_values($this->passkeys[$userId] ?? []);
    }

    public function passkeyUserHandle(int $userId): string
    {
        return $this->handles[$userId] ??= random_bytes(32);
    }

    public function userIdForHandle(string $handle): ?int
    {
        $owners = array_keys(array_filter($this->handles, static fn (string $known): bool => hash_equals($known, $handle)));

        return count($owners) === 1 ? $owners[0] : null;
    }

    public function addPasskey(int $userId, Passkey $passkey): bool
    {
        if (isset($this->passkeys[$userId][$passkey->id])) {
            return false;
        }

        $this->passkeys[$userId][$passkey->id] = $passkey;

        return true;
    }

    public function removePasskey(int $userId, string $id): bool
    {
        if (! isset($this->passkeys[$userId][$id])) {
            return false;
        }

        unset($this->passkeys[$userId][$id]);

        return true;
    }

    public function replacePasskey(int $userId, Passkey $was, Passkey $now): bool
    {
        if ($was->id !== $now->id || ($this->passkeys[$userId][$was->id] ?? null) != $was) {
            return false;
        }

        $this->passkeys[$userId][$was->id] = $now;

        return true;
    }

    public function savePasskeyChallenge(int $userId, string $challenge): void
    {
        $this->challenges[$userId] = $challenge;
    }

    public function passkeyChallenge(int $userId): ?string
    {
        return $this->challenges[$userId] ?? null;
    }

    public function takePasskeyChallenge(int $userId, string $challenge): bool
    {
        if (($this->challenges[$userId] ?? null) !== $challenge) {
            return false;
        }

        unset($this->challenges[$userId]);

        return true;
    }
}
