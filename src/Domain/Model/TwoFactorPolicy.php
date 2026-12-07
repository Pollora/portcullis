<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * What the installation asks of its accounts regarding a second factor.
 */
final readonly class TwoFactorPolicy
{
    /**
     * @param  bool  $enabled  Whether second factors are offered and asked for at all.
     */
    public function __construct(public bool $enabled = false) {}
}
