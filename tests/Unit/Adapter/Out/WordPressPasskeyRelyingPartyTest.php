<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\WordPressPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\Wp;

beforeEach(function (): void {
    $this->site = Wp::$site;
});

afterEach(function (): void {
    Wp::$site = $this->site;
    unset($_ENV[WordPressPasskeyRelyingParty::DOMAIN]);
});

it('is the site that serves the sign-in page', function (): void {
    Wp::$site = 'https://login.example.test/wp';

    $party = (new WordPressPasskeyRelyingParty)->relyingParty();

    expect($party?->id)->toBe('login.example.test')
        ->and($party?->origin)->toBe('https://login.example.test');
});

it('gives the keys the parent domain configured', function (): void {
    Wp::$site = 'https://login.example.test/wp';
    $_ENV[WordPressPasskeyRelyingParty::DOMAIN] = 'example.test';

    expect((new WordPressPasskeyRelyingParty)->relyingParty()?->id)->toBe('example.test');
});

it('is not there over plain HTTP, or for a domain that does not fit', function (string $site, ?string $domain): void {
    Wp::$site = $site;

    if ($domain !== null) {
        $_ENV[WordPressPasskeyRelyingParty::DOMAIN] = $domain;
    }

    expect((new WordPressPasskeyRelyingParty)->relyingParty())->toBeNull();
})->with([
    'plain HTTP' => ['http://example.test/wp', null],
    'another domain' => ['https://example.test/wp', 'example.org'],
]);
