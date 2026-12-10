<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Tests\Support\FakeSecondFactorMethod;
use Pollora\Portcullis\Tests\Support\Wp;

beforeEach(function (): void {
    Wp::reset();
    $this->log = (string) tempnam(sys_get_temp_dir(), 'portcullis');
    $this->previousLog = (string) ini_set('error_log', $this->log);
});

afterEach(function (): void {
    ini_set('error_log', $this->previousLog);
    unlink($this->log);
});

/**
 * @param  list<mixed>  $methods
 */
function registerMethods(array $methods): void
{
    add_filter('pollora/portcullis/second_factor_methods', fn (): array => $methods);
}

it('knows no added method until one is registered', function (): void {
    expect((new FilteredSecondFactorMethods(new WordPressHookRegistrar))->all())->toBe([])
        ->and((new FilteredSecondFactorMethods(new WordPressHookRegistrar))->find('sms'))->toBeNull();
});

it('lists the registered methods by their identifier, the first one winning', function (): void {
    $first = new FakeSecondFactorMethod;
    $second = new FakeSecondFactorMethod;
    $token = new FakeSecondFactorMethod('hardware_key-2');
    registerMethods(['not a method', $first, $second, $token]);

    $methods = (new FilteredSecondFactorMethods(new WordPressHookRegistrar))->all();
    $methods['sms']->verify(7, 'x');

    expect(array_keys($methods))->toBe(['sms', 'hardware_key-2'])
        ->and($methods['hardware_key-2']->id())->toBe('hardware_key-2')
        ->and($first->heard)->toBe([['verify', 7, 'x']])
        ->and($second->heard)->toBe([]);
});

it('refuses an identifier that is taken or malformed', function (string $id): void {
    registerMethods([new FakeSecondFactorMethod($id)]);

    expect((new FilteredSecondFactorMethods(new WordPressHookRegistrar))->all())->toBe([])
        ->and((string) file_get_contents($this->log))->toContain('second factor method ignored: its identifier is invalid or taken');
})->with(['', 'totp', 'email', 'recovery_codes', 'passkey', 'SMS', 'with space', "sms\n", str_repeat('a', 33)]);

it('ignores what is not a list', function (): void {
    add_filter('pollora/portcullis/second_factor_methods', fn (): string => 'oops');

    expect((new FilteredSecondFactorMethods(new WordPressHookRegistrar))->all())->toBe([]);
});

it('passes on what a method answers', function (): void {
    $method = new FakeSecondFactorMethod;
    registerMethods([$method]);
    $found = (new FilteredSecondFactorMethods(new WordPressHookRegistrar))->find('sms');
    assert($found !== null);

    expect($found->label())->toBe('Text message')
        ->and($found->isAvailableFor(7))->toBeTrue()
        ->and($found->prompt(7, true))->toBe('Type the code sent to your phone.')
        ->and($found->canResend())->toBeTrue()
        ->and($found->verify(7, 'open sesame'))->toBeTrue();

    $found->forget(7);

    expect($method->heard)->toBe([['prompt', 7, true], ['verify', 7, 'open sesame'], ['forget', 7, '']]);
});

it('turns the failure of a method into a refusal, without logging what it said', function (): void {
    $method = new FakeSecondFactorMethod;
    $method->broken = true;
    registerMethods([$method]);
    $found = (new FilteredSecondFactorMethods(new WordPressHookRegistrar))->find('sms');
    assert($found !== null);

    expect($found->label())->toBe('sms')
        ->and($found->isAvailableFor(7))->toBeFalse()
        ->and($found->prompt(7, false))->toBe('')
        ->and($found->canResend())->toBeFalse()
        ->and($found->verify(7, 'open sesame'))->toBeFalse();

    $found->forget(7);

    $log = (string) file_get_contents($this->log);

    expect($log)->toContain('second factor method sms failed: RuntimeException')
        ->and(str_contains($log, 'sesame'))->toBeFalse();
});
