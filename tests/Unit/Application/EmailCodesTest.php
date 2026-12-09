<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Domain\Model\EmailCodeDelivery;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingMailbox;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

beforeEach(function (): void {
    $this->factors = new InMemorySecondFactorStore;
    $this->mailbox = new RecordingMailbox;
    $this->clock = new FrozenClock(1_000_000);
    $this->codes = new EmailCodes($this->factors, new WordPressRecoveryCodeHasher, $this->mailbox, $this->clock);
});

it('sends six digits that work once, and keeps only their hash', function (): void {
    expect($this->codes->send(7))->toBe(EmailCodeDelivery::Sent);

    $code = $this->mailbox->lastCode();

    expect($code)->toMatch('/^\d{6}$/D')
        ->and($this->mailbox->received)->toBe([[7, $code, 10]])
        ->and($this->factors->emailCodeHash(7))->not->toContain($code)
        ->and($this->codes->accept(7, substr($code, 0, 3).' '.substr($code, 3)))->toBeTrue()
        ->and($this->codes->accept(7, $code))->toBeFalse();
});

it('refuses another code, and the code of someone else', function (): void {
    $this->codes->send(7);
    $code = $this->mailbox->lastCode();

    expect($this->codes->accept(7, $code === '000000' ? '111111' : '000000'))->toBeFalse()
        ->and($this->codes->accept(8, $code))->toBeFalse()
        ->and($this->codes->accept(7, $code))->toBeTrue();
});

it('refuses a code after ten minutes', function (int $seconds, bool $accepted): void {
    $this->codes->send(7);
    $this->clock->advance($seconds);

    expect($this->codes->accept(7, $this->mailbox->lastCode()))->toBe($accepted);
})->with(['just in time' => [599, true], 'too late' => [600, false]]);

it('does not send another code unless asked, while the last one works', function (int $seconds, bool $again, EmailCodeDelivery $delivery): void {
    $this->codes->send(7);
    $this->clock->advance($seconds);

    expect($this->codes->send(7, $again))->toBe($delivery)
        ->and($this->mailbox->received)->toHaveCount($delivery === EmailCodeDelivery::Sent ? 2 : 1);
})->with([
    'shown again' => [300, false, EmailCodeDelivery::AlreadySent],
    'asked again at once' => [59, true, EmailCodeDelivery::AlreadySent],
    'asked again after a minute' => [60, true, EmailCodeDelivery::Sent],
    'shown once it expired' => [600, false, EmailCodeDelivery::Sent],
]);

it('sends a new code when the last one was used', function (): void {
    $this->codes->send(7);
    $this->codes->accept(7, $this->mailbox->lastCode());

    expect($this->codes->send(7))->toBe(EmailCodeDelivery::Sent);
});

it('sends at most five codes an hour', function (): void {
    for ($sent = 0; $sent < 5; $sent++) {
        expect($this->codes->send(7, true))->toBe(EmailCodeDelivery::Sent);
        $this->clock->advance(60);
    }

    expect($this->codes->send(7, true))->toBe(EmailCodeDelivery::TooMany)
        ->and($this->mailbox->received)->toHaveCount(5);

    // An hour after the first one.
    $this->clock->advance(3600 - 300);

    expect($this->codes->send(7, true))->toBe(EmailCodeDelivery::Sent)
        ->and($this->factors->emailCodeSends(7))->toHaveCount(5);
});

it('keeps nothing of a code that did not leave', function (): void {
    $this->mailbox->undeliverable = true;

    expect($this->codes->send(7))->toBe(EmailCodeDelivery::Failed)
        ->and($this->factors->emailCodeHash(7))->toBeNull()
        ->and($this->factors->emailCodeSends(7))->toBe([]);
});

it('always sends six digits, zeros in front included', function (): void {
    for ($sent = 0; $sent < 60; $sent++) {
        $this->codes->send($sent + 1);

        expect($this->mailbox->lastCode())->toMatch('/^\d{6}$/D');
    }
});

it('keeps the sends of the last hour only', function (): void {
    $this->factors->saveEmailCode(7, 'hash', [1_000_000 - 3600, 1_000_000 - 3599]);

    $this->codes->send(7, true);

    expect($this->factors->emailCodeSends(7))->toBe([1_000_000 - 3599, 1_000_000]);
});

it('mails one code when a second request arrives while the first is sending', function (bool $again): void {
    $meanwhile = [];
    $this->mailbox->whileSending = function () use (&$meanwhile, $again): void {
        $this->mailbox->whileSending = null;
        $meanwhile[] = $this->codes->send(7, $again);
    };

    expect($this->codes->send(7, $again))->toBe(EmailCodeDelivery::Sent)
        ->and($meanwhile)->toBe([EmailCodeDelivery::AlreadySent])
        ->and($this->mailbox->received)->toHaveCount(1);
})->with(['signing in' => [false], 'asked again' => [true]]);

it('lets the next request send after one that failed, or crashed', function (): void {
    $this->mailbox->whileSending = static fn () => throw new RuntimeException('The mailer broke.');

    expect(fn () => $this->codes->send(7))->toThrow(RuntimeException::class);

    $this->mailbox->whileSending = null;
    $this->mailbox->undeliverable = true;

    expect($this->codes->send(7))->toBe(EmailCodeDelivery::Failed);

    $this->mailbox->undeliverable = false;

    expect($this->codes->send(7))->toBe(EmailCodeDelivery::Sent);
});

it('judges a code by the latest sending, whatever the order they were kept in', function (): void {
    $hash = (new WordPressRecoveryCodeHasher)->hash('123456');
    $this->factors->saveEmailCode(7, $hash, [1_000_000 - 10, 1_000_000 - 700]);

    expect($this->codes->send(7, true))->toBe(EmailCodeDelivery::AlreadySent)
        ->and($this->codes->accept(7, '123456'))->toBeTrue();
});
