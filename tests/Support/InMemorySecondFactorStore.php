<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * Reference implementation of the second factor store.
 */
final class InMemorySecondFactorStore implements SecondFactorStorePort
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

    public function forget(int $userId): void
    {
        unset($this->candidates[$userId], $this->grace[$userId], $this->reminded[$userId]);
        unset($this->totp[$userId], $this->codes[$userId]);
    }
}
