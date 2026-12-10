<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyCeremony;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;

/**
 * A verifier that answers as told, and remembers what it was asked.
 */
final class ScriptedPasskeyVerifier implements PasskeyVerifierPort
{
    /** @var list<PasskeyCeremony> Ceremonies an answer was checked against. */
    public array $ceremonies = [];

    /** @var list<string> Answers it was given. */
    public array $answers = [];

    /**
     * @param  Passkey|null  $created  What registering yields.
     * @param  int|null  $counter  What verifying an assertion yields.
     */
    public function __construct(public ?Passkey $created = null, public bool $available = true, public ?int $counter = null) {}

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function register(string $answer, PasskeyCeremony $ceremony, string $userHandle): ?Passkey
    {
        $this->ceremonies[] = $ceremony;
        $this->answers[] = $answer;

        return $this->created;
    }

    public function verify(string $answer, PasskeyCeremony $ceremony, Passkey $key, string $userHandle): ?int
    {
        $this->ceremonies[] = $ceremony;
        $this->answers[] = $answer;

        return $this->counter;
    }
}
