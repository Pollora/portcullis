<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * Where the value of a setting comes from, from the strongest to the weakest.
 *
 * Only {@see self::Database} and {@see self::Default} leave a setting open to
 * the administration: the others are decided by whoever deploys the site.
 */
enum SettingSource: string
{
    case Environment = 'environment';
    case File = 'file';
    case Database = 'database';
    case Default = 'default';

    public function locks(): bool
    {
        return $this === self::Environment || $this === self::File;
    }
}
