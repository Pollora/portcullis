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

const LOCALES = ['de_DE', 'es_ES', 'fr_FR', 'it_IT', 'ja', 'ko_KR', 'nl_NL', 'pl_PL', 'pt_BR', 'ru_RU', 'tr_TR', 'zh_CN'];

it('ships the languages Hornet has', function (): void {
    $shipped = array_map(static fn (string $po): string => substr(basename($po, '.po'), strlen('portcullis-')), glob(PACKAGE.'/languages/*.po') ?: []);

    expect($shipped)->toBe(LOCALES);
});

it('translates every string, placeholders included', function (string $locale): void {
    $strings = Translations::extract(PACKAGE.'/src');
    $translated = Translations::parse((string) file_get_contents(PACKAGE.'/languages/portcullis-'.$locale.'.po'));
    $header = $translated[''][0] ?? '';
    unset($translated['']);

    expect(preg_match('/^Plural-Forms: nplurals=(\d);/m', $header, $forms))->toBe(1)
        ->and(array_diff(array_keys($strings), array_keys($translated)))->toBe([])
        ->and(array_diff(array_keys($translated), array_keys($strings)))->toBe([]);

    foreach ($strings as $string => $plural) {
        $translations = $translated[$string] ?? [];

        expect($translations)->toHaveCount($plural === null ? 1 : (int) ($forms[1] ?? 0));

        foreach ($translations as $translation) {
            expect($translation)->not->toBe('')
                ->and(placeholders($translation))->toBe(placeholders((string) $string), $locale.': '.$string);
        }
    }
})->with(LOCALES);

it('ships what WordPress reads, up to date', function (string $locale): void {
    expect(file_get_contents(PACKAGE.'/languages/portcullis-'.$locale.'.l10n.php'))
        ->toBe(Translations::compile((string) file_get_contents(PACKAGE.'/languages/portcullis-'.$locale.'.po'), $locale), 'Run php tests/i18n.php');
})->with(LOCALES);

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
