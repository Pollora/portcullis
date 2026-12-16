<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Port\Out\PasswordlessSettingPort;

final class SwitchablePasswordlessSetting implements PasswordlessSettingPort
{
    public bool $on = true;

    public function enabled(): bool
    {
        return $this->on;
    }
}
