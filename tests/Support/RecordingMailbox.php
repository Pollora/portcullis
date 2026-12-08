<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Port\Out\EmailCodeSenderPort;

/**
 * Receives the sign-in codes instead of an inbox.
 */
final class RecordingMailbox implements EmailCodeSenderPort
{
    /** @var list<array{int, string, int}> */
    public array $received = [];

    public bool $undeliverable = false;

    /** @var (\Closure(): mixed)|null Runs while a code is being sent, to play a concurrent request. */
    public ?\Closure $whileSending = null;

    public function send(int $userId, string $code, int $minutes): bool
    {
        if ($this->whileSending !== null) {
            ($this->whileSending)();
        }

        if ($this->undeliverable) {
            return false;
        }

        $this->received[] = [$userId, $code, $minutes];

        return true;
    }

    /**
     * The code of the latest email.
     */
    public function lastCode(): string
    {
        return $this->received === [] ? '' : $this->received[count($this->received) - 1][1];
    }
}
