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

    public function send(int $userId, string $code, int $minutes): bool
    {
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
