<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Extracts the strings of the package and compiles its translations.
 *
 * `.po` files are what a translator edits; WordPress reads the `.l10n.php` next
 * to them. `php tests/i18n.php` writes the `.pot` and the `.l10n.php` files.
 */
final class Translations
{
    private const array CALLS = ['__' => 1, 'esc_html__' => 1, 'esc_attr__' => 1, '_n' => 2];

    /**
     * @return array<string, string|null> Each string of `src/`, with its plural form when it has one.
     */
    public static function extract(string $directory): array
    {
        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);
        $strings = [];

        foreach ($files as $path) {
            $tokens = array_values(array_filter(
                PhpToken::tokenize((string) file_get_contents($path)),
                static fn (PhpToken $token): bool => ! $token->isIgnorable(),
            ));

            foreach ($tokens as $index => $token) {
                $arguments = $token->is(T_STRING) ? (self::CALLS[$token->text] ?? null) : null;

                if ($arguments === null || ($tokens[$index + 1]->text ?? '') !== '(' || ! ($tokens[$index + 2] ?? $token)->is(T_CONSTANT_ENCAPSED_STRING)) {
                    continue;
                }

                $strings[self::literal($tokens[$index + 2]->text)] = $arguments === 2 ? self::literal($tokens[$index + 4]->text) : null;
            }
        }

        return $strings;
    }

    /**
     * @param  array<string, string|null>  $strings
     */
    public static function template(array $strings): string
    {
        $template = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"X-Domain: portcullis\\n\"\n";

        foreach ($strings as $string => $plural) {
            $template .= "\nmsgid ".self::quote($string)."\n"
                .($plural === null ? "msgstr \"\"\n" : 'msgid_plural '.self::quote($plural)."\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n");
        }

        return $template;
    }

    /**
     * @return array<string, list<string>> The translations of each string, one per plural form; the header is under ''.
     */
    public static function parse(string $po): array
    {
        $entries = [];

        foreach (preg_split('/\n{2,}/', trim($po)) ?: [] as $block) {
            $values = [];
            $key = null;

            foreach (explode("\n", $block) as $line) {
                if (preg_match('/^(msgid|msgid_plural|msgstr(?:\[\d\])?) (".*")$/D', $line, $found) === 1) {
                    $key = $found[1];
                    $values[$key] = self::unquote($found[2]);
                } elseif ($key !== null && str_starts_with($line, '"')) {
                    $values[$key] .= self::unquote($line);
                }
            }

            if (isset($values['msgid'])) {
                $entries[$values['msgid']] = array_values(array_filter(
                    $values,
                    static fn (string $name): bool => str_starts_with($name, 'msgstr'),
                    ARRAY_FILTER_USE_KEY,
                ));
            }
        }

        return $entries;
    }

    /**
     * The `.l10n.php` WordPress reads, from the content of a `.po`.
     */
    public static function compile(string $po, string $locale): string
    {
        $entries = self::parse($po);
        $header = $entries[''][0] ?? '';

        if (preg_match('/^Plural-Forms: (.+)$/m', $header, $plural) !== 1) {
            throw new RuntimeException('The .po of '.$locale.' says nothing of its plural forms.');
        }

        unset($entries['']);
        $messages = '';

        foreach ($entries as $string => $translations) {
            $messages .= '        '.var_export((string) $string, true).' => '.implode('."\0".', array_map(static fn (string $text): string => var_export($text, true), $translations)).",\n";
        }

        return "<?php\n\ndeclare(strict_types=1);\n\n// Written by tests/i18n.php from portcullis-{$locale}.po: edit that file, not this one.\nreturn [\n"
            ."    'domain' => 'portcullis',\n"
            ."    'language' => ".var_export($locale, true).",\n"
            ."    'plural-forms' => ".var_export($plural[1], true).",\n"
            ."    'messages' => [\n{$messages}    ],\n];\n";
    }

    private static function literal(string $token): string
    {
        $body = substr($token, 1, -1);

        return $token[0] === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $body) : stripcslashes($body);
    }

    private static function quote(string $text): string
    {
        return '"'.addcslashes($text, "\"\\\n").'"';
    }

    private static function unquote(string $quoted): string
    {
        return stripcslashes(substr($quoted, 1, -1));
    }
}
