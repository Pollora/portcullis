<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Throwable;

/**
 * Keeps the failure of an added method from breaking the sign-on, and from
 * letting anyone in: every error is a refusal.
 *
 * Only the class of an exception is logged, as its message may quote the answer.
 */
final class GuardedSecondFactorMethod implements SecondFactorMethod
{
    public function __construct(
        private readonly SecondFactorMethod $method,
        private readonly string $id,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->guarded(fn (): string => $this->method->label(), $this->id);
    }

    public function isAvailableFor(int $userId): bool
    {
        return $this->guarded(fn (): bool => $this->method->isAvailableFor($userId), false);
    }

    public function prompt(int $userId, bool $again): string
    {
        return $this->guarded(fn (): string => $this->method->prompt($userId, $again), '');
    }

    public function canResend(): bool
    {
        return $this->guarded(fn (): bool => $this->method->canResend(), false);
    }

    public function verify(int $userId, string $answer): bool
    {
        return $this->guarded(fn (): bool => $this->method->verify($userId, $answer), false);
    }

    public function forget(int $userId): void
    {
        $this->guarded(function () use ($userId): bool {
            $this->method->forget($userId);

            return true;
        }, false);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @param  T  $otherwise
     * @return T
     */
    private function guarded(callable $call, mixed $otherwise): mixed
    {
        try {
            return $call();
        } catch (Throwable $throwable) {
            error_log('[portcullis] second factor method '.$this->id.' failed: '.$throwable::class);

            return $otherwise;
        }
    }
}
