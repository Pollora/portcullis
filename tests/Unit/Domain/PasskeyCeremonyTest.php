<?php

declare(strict_types=1);

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyCeremony;

beforeEach(function (): void {
    $this->ceremony = new PasskeyCeremony("\xfb\xff", 'example.com', ['https://example.com']);
    $this->keys = [
        new Passkey("\x01", 'key', 0, 'example.com', 'Here', 1, null, ['usb']),
        new Passkey("\x02", 'key', 0, 'other.example', 'Elsewhere', 1),
        new Passkey("\x03", 'key', 0, 'example.com', 'No transport', 1),
    ];
});

it('asks to create a verified, discoverable key, unlike those of the account here', function (): void {
    expect($this->ceremony->creationOptions('Site', "\x00\xff", 'ada', 'Ada', $this->keys))->toBe([
        'rp' => ['name' => 'Site', 'id' => 'example.com'],
        'user' => ['id' => 'AP8', 'name' => 'ada', 'displayName' => 'Ada'],
        'challenge' => '-_8',
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -8], ['type' => 'public-key', 'alg' => -257]],
        'timeout' => 300000,
        'excludeCredentials' => [['type' => 'public-key', 'id' => 'AQ', 'transports' => ['usb']], ['type' => 'public-key', 'id' => 'Aw']],
        'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'required'],
        'attestation' => 'none',
        'extensions' => ['credProps' => true],
    ]);
});

it('asks to sign with a key of the account made for this domain, the person verified', function (): void {
    expect($this->ceremony->requestOptions($this->keys))->toBe([
        'challenge' => '-_8',
        'rpId' => 'example.com',
        'allowCredentials' => [['type' => 'public-key', 'id' => 'AQ', 'transports' => ['usb']], ['type' => 'public-key', 'id' => 'Aw']],
        'userVerification' => 'required',
        'timeout' => 300000,
    ]);
});

it('reads which key an answer comes from', function (string $answer, ?string $id): void {
    expect(PasskeyCeremony::credentialOf($answer))->toBe($id);
})->with([
    'raw identifier' => ['{"id":"Ag","rawId":"AQ"}', "\x01"],
    'identifier only' => ['{"id":"AQ"}', "\x01"],
    'empty' => ['{"rawId":""}', null],
    'not base64url' => ['{"rawId":"A+"}', null],
    'not text' => ['{"rawId":1}', null],
    'not JSON' => ['nope', null],
]);

it('reads whether the authenticator keeps the key itself', function (string $answer, ?bool $discoverable): void {
    expect(PasskeyCeremony::discoverableOf($answer))->toBe($discoverable);
})->with([
    'kept' => ['{"clientExtensionResults":{"credProps":{"rk":true}}}', true],
    'not kept' => ['{"clientExtensionResults":{"credProps":{"rk":false}}}', false],
    'no property' => ['{"clientExtensionResults":{"credProps":{}}}', null],
    'no extension' => ['{"clientExtensionResults":{}}', null],
    'no results' => ['{"id":"a"}', null],
    'not a boolean' => ['{"clientExtensionResults":{"credProps":{"rk":"true"}}}', null],
    'results of another shape' => ['{"clientExtensionResults":"x"}', null],
    'properties of another shape' => ['{"clientExtensionResults":{"credProps":"x"}}', null],
    'not an answer' => ['[]', null],
    'not JSON' => ['nope', null],
]);

it('reads which account an answer names', function (string $answer, ?string $handle): void {
    expect(PasskeyCeremony::userHandleOf($answer))->toBe($handle);
})->with([
    'a handle' => ['{"response":{"userHandle":"-_8AYQ"}}', "\xfb\xff\x00a"],
    'an empty one' => ['{"response":{"userHandle":""}}', null],
    'none' => ['{"response":{}}', null],
    'not base64url' => ['{"response":{"userHandle":"***"}}', null],
    'not text' => ['{"response":{"userHandle":7}}', null],
    'a response of another shape' => ['{"response":"x"}', null],
    'no response' => ['{"id":"a"}', null],
    'not JSON' => ['nope', null],
]);
