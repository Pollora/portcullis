<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Port\Out\HookRegistrarPort;

/**
 * Loads the translations shipped with the package.
 *
 * A Composer package gets none from translate.wordpress.org, and sits outside
 * the web root, where WordPress does not look by itself.
 */
final class TranslationLoader
{
    private const string DOMAIN = 'portcullis';

    public function __construct(
        private readonly HookRegistrarPort $hooks,
        private readonly string $languages = __DIR__.'/../../../../languages',
    ) {}

    public function register(): void
    {
        $this->hooks->addAction('init', [$this, 'load'], 10, 0);
        // Fired when an email is written in the language of its recipient.
        $this->hooks->addAction('change_locale', [$this, 'load'], 10, 0);
    }

    /**
     * @internal Hooked on `init` and `change_locale`.
     */
    public function load(): void
    {
        $file = $this->file(determine_locale());

        // Whatever another locale loaded is let go first, or it would keep answering.
        unload_textdomain(self::DOMAIN, true);

        if ($file !== null) {
            // WordPress reads the .l10n.php next to this name; the .mo need not exist.
            load_textdomain(self::DOMAIN, substr($file, 0, -strlen('l10n.php')).'mo');
        }
    }

    /**
     * The translations of the locale, or else of its language: `fr_BE` and
     * `fr_CA` are served the French ones.
     */
    private function file(string $locale): ?string
    {
        $language = explode('_', $locale)[0];

        foreach ([$locale, $language.'_'.strtoupper($language)] as $candidate) {
            $file = sprintf('%s/%s-%s.l10n.php', $this->languages, self::DOMAIN, $candidate);

            if (is_file($file)) {
                return $file;
            }
        }

        return null;
    }
}
