<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\GenericLostPasswordAnswer;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Tests\Support\FakeLoginStep;
use Pollora\Portcullis\Tests\Support\ResponseSent;
use Pollora\Portcullis\Tests\Support\Wp;

beforeEach(function (): void {
    $this->step = new FakeLoginStep;
    (new GenericLostPasswordAnswer($this->step, new WordPressHookRegistrar))->register();
    do_action('login_init');
});

afterEach(function (): void {
    unset($_REQUEST['redirect_to']);
});

/**
 * What WordPress asks its filter after looking an account up.
 */
function lostPassword(WP_Error $errors, mixed $account): mixed
{
    return apply_filters('lostpassword_errors', $errors, $account);
}

it('sends an unknown account where a known one is sent', function (WP_Error $errors): void {
    expect(fn (): mixed => lostPassword($errors, false))->toThrow(ResponseSent::class)
        ->and($this->step->sentTo)->toBe('wp-login.php?checkemail=confirm');
})->with([
    'a login, which core refuses only after the filter' => [new WP_Error],
    'an address, which core has refused already' => [new WP_Error('invalid_email', 'There is no account')],
]);

it('follows the destination the form asked for, as core does for a known account', function (): void {
    $_REQUEST['redirect_to'] = 'https://example.test/sent';

    expect(fn (): mixed => lostPassword(new WP_Error, false))->toThrow(ResponseSent::class)
        ->and($this->step->sentTo)->toBe('https://example.test/sent');
});

it('keeps the default destination when the one asked for is not a string or is empty', function (mixed $asked): void {
    $_REQUEST['redirect_to'] = $asked;

    expect(fn (): mixed => lostPassword(new WP_Error, false))->toThrow(ResponseSent::class)
        ->and($this->step->sentTo)->toBe('wp-login.php?checkemail=confirm');
})->with(['empty' => [''], 'an array' => [['https://example.test/']]]);

it('leaves a known account to WordPress', function (): void {
    $errors = new WP_Error;

    expect(lostPassword($errors, new WP_User(42, 'jane', 'jane')))->toBe($errors)
        ->and($this->step->sentTo)->toBeNull();
});

it('shows the errors that do not depend on the account', function (string $code): void {
    $errors = new WP_Error($code, 'Try again.');

    expect(lostPassword($errors, false))->toBe($errors)
        ->and($this->step->sentTo)->toBeNull();
})->with(['empty_username', 'captcha_failed']);

it('shows such an error beside the unknown address too', function (): void {
    $errors = new WP_Error('invalid_email', 'There is no account');
    $errors->add('captcha_failed', 'Try again.');

    expect(lostPassword($errors, false))->toBe($errors)
        ->and($this->step->sentTo)->toBeNull();
});

it('leaves a caller other than the login screen with its answer', function (): void {
    Wp::$fired = [];
    $errors = new WP_Error;

    expect(lostPassword($errors, false))->toBe($errors)
        ->and($this->step->sentTo)->toBeNull();
});

it('passes something that is not an error object through', function (): void {
    expect(apply_filters('lostpassword_errors', 'nothing', false))->toBe('nothing')
        ->and($this->step->sentTo)->toBeNull();
});
