<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use RuntimeException;

/**
 * An added method accepting `open sesame`, which records what it is asked.
 */
final class FakeSecondFactorMethod implements SecondFactorMethod
{
    /** @var list<array{string, int, bool|string}> */
    public array $heard = [];

    public bool $available = true;

    public bool $resends = true;

    public bool $broken = false;

    public function __construct(private readonly string $id = 'sms') {}

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->answer('Text message');
    }

    public function isAvailableFor(int $userId): bool
    {
        return $this->answer($this->available);
    }

    public function prompt(int $userId, bool $again): string
    {
        $this->heard[] = ['prompt', $userId, $again];

        return $this->answer('Type the code sent to your phone.');
    }

    public function canResend(): bool
    {
        return $this->answer($this->resends);
    }

    public function verify(int $userId, string $answer): bool
    {
        $this->heard[] = ['verify', $userId, $answer];

        return $this->answer($answer === 'open sesame');
    }

    public function forget(int $userId): void
    {
        $this->heard[] = ['forget', $userId, ''];
        $this->answer(true);
    }

    /**
     * @template T
     *
     * @param  T  $value
     * @return T
     */
    private function answer(mixed $value): mixed
    {
        if ($this->broken) {
            throw new RuntimeException('the answer was open sesame');
        }

        return $value;
    }
}
