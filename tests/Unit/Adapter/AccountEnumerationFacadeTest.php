<?php

declare(strict_types=1);

use Pollora\Portcullis\AccountEnumeration;

afterEach(function (): void {
    AccountEnumeration::answer(false);
});

it('says the accounts are not hidden when the package is not booted', function (): void {
    expect(AccountEnumeration::isProtected())->toBeFalse();
});

it('answers what it was told', function (bool $protected): void {
    AccountEnumeration::answer($protected);

    expect(AccountEnumeration::isProtected())->toBe($protected);
})->with(['hidden' => [true], 'listed' => [false]]);
