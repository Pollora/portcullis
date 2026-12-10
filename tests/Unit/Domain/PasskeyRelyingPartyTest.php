<?php

declare(strict_types=1);

use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;

it('belongs to the host of the sign-in page', function (string $url, ?string $domain, string $id, string $origin): void {
    $party = PasskeyRelyingParty::at($url, $domain);

    expect($party?->id)->toBe($id)
        ->and($party?->origin)->toBe($origin);
})->with([
    'host' => ['https://www.example.com/wp-login.php', null, 'www.example.com', 'https://www.example.com'],
    'upper case' => ['HTTPS://WWW.Example.COM/cms/wp-login.php', null, 'www.example.com', 'https://www.example.com'],
    'port kept in the origin' => ['https://example.com:8443/wp-login.php', null, 'example.com', 'https://example.com:8443'],
    'parent domain' => ['https://login.example.com/wp-login.php', ' Example.com ', 'example.com', 'https://login.example.com'],
    'same domain named' => ['https://example.com/wp-login.php', 'example.com', 'example.com', 'https://example.com'],
    'empty domain' => ['https://example.com/wp-login.php', '', 'example.com', 'https://example.com'],
    'localhost over http' => ['http://localhost:8080/wp-login.php', null, 'localhost', 'http://localhost:8080'],
    'local subdomain over http' => ['http://site.localhost/wp-login.php', null, 'site.localhost', 'http://site.localhost'],
]);

it('is not there where browsers refuse passkeys', function (string $url, ?string $domain): void {
    expect(PasskeyRelyingParty::at($url, $domain))->toBeNull();
})->with([
    'plain http' => ['http://example.com/wp-login.php', null],
    'no scheme' => ['example.com/wp-login.php', null],
    'other scheme' => ['ftp://example.com/', null],
    'IPv4 address' => ['https://192.0.2.1/wp-login.php', null],
    'IPv6 address' => ['https://[2001:db8::1]/wp-login.php', null],
    'not an address' => ['https://', null],
    'unrelated domain' => ['https://example.com/wp-login.php', 'example.org'],
    'suffix without a dot boundary' => ['https://badexample.com/wp-login.php', 'example.com'],
    'child of the host' => ['https://example.com/wp-login.php', 'login.example.com'],
    'top-level domain' => ['https://example.com/wp-login.php', 'com'],
    'localhost lookalike' => ['http://localhost.example.com/', null],
]);

it('starts a ceremony on its domain and origin', function (): void {
    $ceremony = PasskeyRelyingParty::at('https://login.example.com/wp-login.php', 'example.com')?->ceremony('challenge');

    expect($ceremony?->challenge)->toBe('challenge')
        ->and($ceremony?->rpId)->toBe('example.com')
        ->and($ceremony?->origins)->toBe(['https://login.example.com']);
});
