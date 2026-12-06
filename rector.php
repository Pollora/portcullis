<?php

declare(strict_types=1);

use Pollora\Harness\Profile;
use Pollora\Harness\Rector\Preset;
use Rector\CodingStyle\Rector\ClassMethod\NewlineBeforeNewAssignSetRector;
use Rector\Php83\Rector\ClassConst\AddTypeToConstRector;

return Preset::configure(__DIR__, Profile::Core)
    ->withSkip([
        NewlineBeforeNewAssignSetRector::class => [__DIR__.'/src/Bootstrap.php'], // Same reason as AddTypeToConstRector below: any edit of Bootstrap.php fails the changed-files mutation gate.
        AddTypeToConstRector::class => [__DIR__.'/src/Bootstrap.php'], // Bootstrap.php is loaded by composer autoload.files before the tests, so the changed-files mutation gate cannot mutate it and fails on any edit; typing its one private constant is not worth that.
    ]);
