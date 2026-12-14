<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressSecondFactorEvents;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\Wp;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

beforeEach(function (): void {
    $user = new WP_User(7, 'ada');
    $user->user_email = 'ada@example.test';
    Wp::$usersById[7] = $user;

    $this->events = new WordPressSecondFactorEvents(new WordPressHookRegistrar);
    $this->log = tempnam(sys_get_temp_dir(), 'portcullis-log');
    $this->previousLog = ini_set('error_log', $this->log);
});

afterEach(function (): void {
    ini_set('error_log', (string) $this->previousLog);
    unlink($this->log);
});

it('fires an action and writes to the owner', function (Closure $happen, string $hook, array $arguments, string $subject, string $text): void {
    $heard = [];
    add_action($hook, function (mixed ...$args) use (&$heard): void {
        $heard = $args;
    }, 10, 3);

    $happen($this->events);

    expect($heard)->toBe($arguments)
        ->and(Login::$mails)->toHaveCount(1)
        ->and(Login::$mails[0]['to'])->toBe('ada@example.test')
        ->and(Login::$mails[0]['subject'])->toBe('[Bee & Co] '.$subject)
        ->and(substr(Login::$mails[0]['message'], 0, strlen($text)))->toBe($text)
        ->and(Login::$mails[0]['message'])->toContain("If it was not you, change your password and contact an administrator of the site.\n\nBee & Co\n")
        ->and(Login::$locales)->toBe([]);
})->with([
    'enabled' => [fn (SecondFactorEventsPort $events) => $events->enabled(7), 'pollora/portcullis/second_factor_enabled', [7, 'totp'], 'Two-factor authentication is on', 'An authenticator app now protects your account.'],
    'passkey added' => [fn (SecondFactorEventsPort $events) => $events->enabled(7, false, 'passkey'), 'pollora/portcullis/second_factor_enabled', [7, 'passkey'], 'A passkey was added', 'A new passkey can now confirm your sign-ins.'],
    'turned off' => [fn (SecondFactorEventsPort $events) => $events->disabled(7, false), 'pollora/portcullis/second_factor_disabled', [7, false], 'Two-factor authentication is off', 'Two-factor authentication was turned off for your account.'],
    'removed by an operator' => [fn (SecondFactorEventsPort $events) => $events->disabled(7, true), 'pollora/portcullis/second_factor_disabled', [7, true], 'Two-factor authentication is off', 'An administrator removed two-factor authentication from your account.'],
    'codes renewed' => [fn (SecondFactorEventsPort $events) => $events->recoveryCodesRenewed(7), 'pollora/portcullis/second_factor_recovery_codes_renewed', [7], 'New recovery codes', 'New recovery codes were created for your account.'],
    'recovery code used' => [fn (SecondFactorEventsPort $events) => $events->recoveryCodeUsed(7, 4), 'pollora/portcullis/second_factor_recovery_code_used', [7, 4], 'A recovery code was used', "A recovery code of your account was used. 4 recovery codes left.\n"],
    'few codes left' => [fn (SecondFactorEventsPort $events) => $events->recoveryCodeUsed(7, 3), 'pollora/portcullis/second_factor_recovery_code_used', [7, 3], 'A recovery code was used', 'A recovery code of your account was used. 3 recovery codes left. Create new ones'],
    'app removed' => [fn (WordPressSecondFactorEvents $events) => $events->codeMethodRemoved(7, 'totp'), 'pollora/portcullis/second_factor_method_removed', [7, 'totp'], 'Your account now signs in with passkeys', 'Your authenticator app was removed: your passkeys, or a recovery code, now confirm your sign-ins.'],
    'email removed' => [fn (WordPressSecondFactorEvents $events) => $events->codeMethodRemoved(7, 'email'), 'pollora/portcullis/second_factor_method_removed', [7, 'email'], 'Your account now signs in with passkeys', 'Codes are no longer sent by email: your passkeys, or a recovery code, now confirm your sign-ins.'],
    'added method removed' => [fn (WordPressSecondFactorEvents $events) => $events->codeMethodRemoved(7, 'added'), 'pollora/portcullis/second_factor_method_removed', [7, 'added'], 'Your account now signs in with passkeys', 'Your second factor was removed: your passkeys, or a recovery code, now confirm your sign-ins.'],
    'locked out' => [fn (SecondFactorEventsPort $events) => $events->lockedOut(7, 0, false), 'pollora/portcullis/second_factor_locked_out', [7, 0, false], 'Too many wrong codes', 'The second check of your account failed too many times. It is on hold until 1970-01-01 00:00 (UTC).'],
]);

it('logs a lockout, in the shape of the login lockouts', function (bool $long, string $tier): void {
    $this->events->lockedOut(7, 0, $long);

    expect(file_get_contents($this->log))->toContain('[portcullis] lockout scope=second_factor user=7 until=1970-01-01T00:00:00Z tier='.$tier);
})->with([[false, 'regular'], [true, 'long']]);

it('lets the host change or drop the email', function (): void {
    add_filter('pollora/portcullis/second_factor_email', fn (array $email, string $event, int $userId): array => ['to' => 'security@example.test'] + $email + ['seen' => [$event, $userId]], 10, 3);

    $this->events->enabled(7);

    expect(Login::$mails[0]['to'])->toBe('security@example.test');

    add_filter('pollora/portcullis/second_factor_email', fn (): bool => false, 20);
    $this->events->enabled(7);

    expect(Login::$mails)->toHaveCount(1);
});

it('sends nothing for an email the host left incomplete', function (string $missing): void {
    add_filter('pollora/portcullis/second_factor_email', fn (array $email): array => array_diff_key($email, [$missing => true]));

    $this->events->enabled(7);

    expect(Login::$mails)->toBe([]);
})->with(['to', 'subject', 'message']);

it('still fires the action for an account that cannot be written to', function (int $userId): void {
    Wp::$usersById[8] = new WP_User(8, 'no-address');

    $this->events->enabled($userId);

    expect(Wp::$fired['pollora/portcullis/second_factor_enabled'])->toBe(1)
        ->and(Login::$mails)->toBe([]);
})->with([[8], [99]]);

it('never lets a failing listener reach the sign-on', function (): void {
    add_action('pollora/portcullis/second_factor_enabled', fn () => throw new RuntimeException('mail server down'));

    $this->events->enabled(7);

    expect(file_get_contents($this->log))->toContain('A second factor notification failed: mail server down');
});

it('emails a sign-in code, which reaches no action and no log', function (): void {
    $seen = '';
    add_filter('pollora/portcullis/second_factor_email', function (array $email, string $event) use (&$seen): array {
        $seen = $event;

        return $email;
    }, 10, 2);

    expect($this->events->send(7, '042517', 10))->toBeTrue()
        ->and($seen)->toBe('sign_in_code')
        ->and(Login::$mails[0]['to'])->toBe('ada@example.test')
        ->and(Login::$mails[0]['subject'])->toBe('[Bee & Co] Your sign-in code')
        ->and(Login::$mails[0]['message'])->toStartWith("Your sign-in code: 042517\n\nIt works once, for 10 minutes.\n\nIf you are not signing in, someone knows your password: change it.\n\nBee & Co\n")
        ->and(array_keys(Wp::$fired))->not->toContain('pollora/portcullis/second_factor_sign_in_code')
        ->and(file_get_contents($this->log))->toBe('');
});

it('says the code did not leave, without logging what the mailer said', function (): void {
    add_filter('pollora/portcullis/second_factor_email', function (array $email): array {
        if (is_string($email['message'])) {
            throw new RuntimeException($email['message']);
        }

        return $email;
    });

    expect($this->events->send(7, '042517', 10))->toBeFalse()
        ->and(file_get_contents($this->log))->toContain('A sign-in code could not be sent: RuntimeException')
        ->and(str_contains((string) file_get_contents($this->log), '042517'))->toBeFalse();
});

it('says the code did not leave for an account without an address', function (): void {
    expect($this->events->send(99, '042517', 10))->toBeFalse();
});

it('says which kind of second factor was turned on', function (bool $byEmail, ?string $method, string $kind): void {
    $heard = null;
    add_action('pollora/portcullis/second_factor_enabled', function (int $user, string $given) use (&$heard): void {
        $heard = $given;
    }, 10, 2);

    $this->events->enabled(7, $byEmail, $method);

    expect($heard)->toBe($kind);
})->with(['codes by email' => [true, null, 'email'], 'an added method' => [false, 'Text message', 'added'], 'a passkey' => [false, 'passkey', 'passkey']]);

it('names the email of a removed method for the host', function (): void {
    $seen = [];
    add_filter('pollora/portcullis/second_factor_email', function (array $email, string $event, int $userId) use (&$seen): array {
        $seen = [$event, $userId];

        return $email;
    }, 10, 3);

    $this->events->codeMethodRemoved(7, 'email');

    expect($seen)->toBe(['method_removed', 7]);
});

it('never lets a failing listener of a removed method reach the screen', function (): void {
    add_action('pollora/portcullis/second_factor_method_removed', fn () => throw new RuntimeException('mail server down'));

    $this->events->codeMethodRemoved(7, 'totp');

    expect(file_get_contents($this->log))->toContain('mail server down');
});
