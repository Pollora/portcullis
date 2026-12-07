<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * A setting that was written somewhere and could not be used.
 */
final readonly class IgnoredSetting
{
    /**
     * @param  string|null  $key  Name as written, `null` when what holds the settings is not an array.
     */
    public function __construct(
        public SettingSource $source,
        public ?string $key = null,
    ) {}

    /**
     * For the logs.
     */
    public function message(): string
    {
        return $this->key === null
            ? sprintf('The two-factor settings from the %s are ignored: an array is expected.', $this->source->value)
            : sprintf('The two-factor setting "%s" from the %s is ignored: unknown name or unusable value.', $this->key, $this->source->value);
    }
}
