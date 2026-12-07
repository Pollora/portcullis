<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Closure;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;
use Throwable;

/**
 * The `two_factor` section of the configuration file.
 *
 * On Pollora that is `config/pollora/portcullis.php`. Elsewhere, define the same
 * array as the `PORTCULLIS_CONFIG` constant before WordPress loads; when it is
 * defined, it replaces the application's file.
 */
final class FileTwoFactorSettings implements TwoFactorSettingsLayerPort
{
    public const string CONSTANT = 'PORTCULLIS_CONFIG';

    public const string APPLICATION_KEY = 'pollora.portcullis';

    /**
     * @var Closure(): mixed
     */
    private readonly Closure $configuration;

    /**
     * @param  (Closure(): mixed)|null  $configuration  The whole configuration, `null` to find it.
     */
    public function __construct(?Closure $configuration = null)
    {
        $this->configuration = $configuration ?? self::find(...);
    }

    public function source(): SettingSource
    {
        return SettingSource::File;
    }

    public function section(): mixed
    {
        $configuration = ($this->configuration)();

        return is_array($configuration) ? $configuration['two_factor'] ?? null : $configuration;
    }

    private static function find(): mixed
    {
        if (defined(self::CONSTANT)) {
            return constant(self::CONSTANT);
        }

        if (! function_exists('config')) {
            return null;
        }

        try {
            return config(self::APPLICATION_KEY);
        } catch (Throwable) {
            // A `config()` with no application behind it: there is no file to read.
            return null;
        }
    }
}
