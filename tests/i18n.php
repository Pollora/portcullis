<?php

declare(strict_types=1);

use Pollora\Portcullis\Tests\Support\Translations;

// Rewrites languages/portcullis.pot from src/, and each .l10n.php from its .po.

require __DIR__.'/../vendor/autoload.php';

$languages = __DIR__.'/../languages';

file_put_contents($languages.'/portcullis.pot', Translations::template(Translations::extract(__DIR__.'/../src')));

foreach (glob($languages.'/portcullis-*.po') ?: [] as $po) {
    $locale = substr(basename($po, '.po'), strlen('portcullis-'));
    file_put_contents($languages.'/portcullis-'.$locale.'.l10n.php', Translations::compile((string) file_get_contents($po), $locale));
}
