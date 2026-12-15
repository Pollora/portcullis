<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Whether a passkey may open an account on its own, with no password.
 *
 * @internal Implemented by the bundled adapters.
 */
interface PasswordlessSettingPort
{
    public function enabled(): bool;
}
