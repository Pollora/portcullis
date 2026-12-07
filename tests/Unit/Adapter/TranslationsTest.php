<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\TranslationLoader;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\Translations;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

const PACKAGE = __DIR__.'/../../..';

/**
 * @return list<string> The placeholders of a string, sorted: a translation may move them, not lose them.
 */
function placeholders(string $text): array
{
    preg_match_all('/%(?:\d\$)?[ds]|<\/?strong>|`[^`]+`|PORTCULLIS_[A-Z_]+/', $text, $found);
    $found = $found[0];
    sort($found);

    return $found;
}

it('has the template the source gives', function (): void {
    expect(file_get_contents(PACKAGE.'/languages/portcullis.pot'))
        ->toBe(Translations::template(Translations::extract(PACKAGE.'/src')), 'Run php tests/i18n.php');
});

it('translates every string into French, placeholders included', function (): void {
    $strings = Translations::extract(PACKAGE.'/src');
    $french = Translations::parse((string) file_get_contents(PACKAGE.'/languages/portcullis-fr_FR.po'));
    unset($french['']);

    expect(array_keys($french))->toBe(array_keys($strings));

    foreach ($strings as $string => $plural) {
        $translations = $french[$string] ?? [];

        expect($translations)->toHaveCount($plural === null ? 1 : 2);

        foreach ($translations as $translation) {
            expect($translation)->not->toBe('')
                ->and(placeholders($translation))->toBe(placeholders((string) $string));
        }
    }
});

it('ships what WordPress reads, up to date', function (): void {
    expect(file_get_contents(PACKAGE.'/languages/portcullis-fr_FR.l10n.php'))
        ->toBe(Translations::compile((string) file_get_contents(PACKAGE.'/languages/portcullis-fr_FR.po'), 'fr_FR'), 'Run php tests/i18n.php');
});

it('loads the file of the locale, or of its language', function (string $locale): void {
    Login::$locale = $locale;
    (new TranslationLoader(new WordPressHookRegistrar))->register();

    do_action('init');

    expect(Login::$textdomains[0])->toBe(['unload', 'portcullis', true])
        ->and(Login::$textdomains[1][0])->toBe('load')
        ->and(Login::$textdomains[1][2])->toEndWith('/languages/portcullis-fr_FR.mo')
        ->and(is_file(substr((string) Login::$textdomains[1][2], 0, -2).'l10n.php'))->toBeTrue();
})->with([['fr_FR'], ['fr_BE'], ['fr_CA']]);

it('only lets go of the previous language when it has none', function (): void {
    Login::$locale = 'en_US';
    (new TranslationLoader(new WordPressHookRegistrar))->register();

    do_action('change_locale');

    expect(Login::$textdomains)->toBe([['unload', 'portcullis', true]]);
});
