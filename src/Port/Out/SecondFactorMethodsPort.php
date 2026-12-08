<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * The second factors added to Portcullis.
 */
interface SecondFactorMethodsPort
{
    /**
     * @return array<string, SecondFactorMethod> By identifier.
     */
    public function all(): array;

    public function find(string $id): ?SecondFactorMethod;
}
