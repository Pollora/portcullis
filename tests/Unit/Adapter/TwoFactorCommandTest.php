<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\Cli\PortcullisCommand;
use Pollora\Portcullis\Adapter\In\WordPress\Cli\TwoFactorCommand;
use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\TwoFactorPluginFactors;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\ImportLegacyFactors;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Tests\Support\CliHalt;
use Pollora\Portcullis\Tests\Support\ExplodingAttemptStore;
use Pollora\Portcullis\Tests\Support\FakeSecondFactorMethod;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\InMemorySlugProvider;
use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\Wp;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

const TWO_FACTOR_CLI_SECRET = 'a-secret-long-enough-for-the-two-factor-command';

beforeEach(function (): void {
    $user = new WP_User(7, 'camille');
    Wp::$usersById[7] = $user;
    Wp::$usersByLogin['camille'] = $user;
    Wp::$usersByEmail['camille@example.test'] = $user;

    $this->factors = new InMemorySecondFactorStore;
    $this->events = new RecordingSecondFactorEvents;
    $this->cipher = new SodiumSecretCipher(TWO_FACTOR_CLI_SECRET);
});

function twoFactorCommand(InMemorySecondFactorStore $factors, SodiumSecretCipher $cipher, AttemptStorePort $attempts = new InMemoryAttemptStore, RecordingSecondFactorEvents $events = new RecordingSecondFactorEvents): TwoFactorCommand
{
    return new TwoFactorCommand($factors, $cipher, $attempts, new DeriveSubjects(TWO_FACTOR_CLI_SECRET), $events, new FilteredSecondFactorMethods(new WordPressHookRegistrar), new ImportLegacyFactors(new TwoFactorPluginFactors, $factors, $cipher, new FrozenClock(3_000_000)), $factors);
}

it('says what an account has set up, found by ID, login or email', function (string $user): void {
    $this->factors->saveTotp(7, $this->cipher->seal('KEY', 7), 1);
    $this->factors->replaceRecoveryCodes(7, ['a', 'b']);

    twoFactorCommand($this->factors, $this->cipher)->status([$user]);

    expect(WP_CLI::$lines)->toBe(['Authenticator app: set up.', 'Recovery codes:    2 left.'])
        ->and(WP_CLI::$warnings)->toBe([]);
})->with(['7', 'camille', 'camille@example.test', ' camille ']);

it('says when nothing is set up', function (): void {
    twoFactorCommand($this->factors, $this->cipher)->status(['camille']);

    expect(WP_CLI::$lines)->toBe(['Authenticator app: not set up.', 'Recovery codes:    0 left.'])
        ->and(WP_CLI::$warnings)->toBe([]);
});

it('lists the passkeys of an account, with the domain each belongs to', function (): void {
    $this->factors->saveTotp(7, $this->cipher->seal('KEY', 7), 1);
    $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Phone', 1));
    $this->factors->addPasskey(7, new Passkey('two', 'cose', 0, 'old.example', 'Key', 2));

    twoFactorCommand($this->factors, $this->cipher)->status(['camille']);

    expect(WP_CLI::$lines)->toBe(['Authenticator app: set up.', 'Passkeys:          2: Phone (example.test), Key (old.example).', 'Recovery codes:    0 left.']);
});

it('says when passkeys alone protect an account', function (): void {
    $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Phone', 1));
    $this->factors->replaceRecoveryCodes(7, ['a']);

    twoFactorCommand($this->factors, $this->cipher)->status(['camille']);

    expect(WP_CLI::$lines)->toBe([
        'Authenticator app: not set up.',
        'Passkeys:          1: Phone (example.test).',
        'Passkeys only:     a passkey or a recovery code completes sign-in.',
        'Recovery codes:    1 left.',
    ]);
});

it('does not call passkeys alone an account that also has a method giving codes', function (): void {
    $this->factors->enableEmail(7);
    $this->factors->addPasskey(7, new Passkey('one', 'cose', 0, 'example.test', 'Phone', 1));

    twoFactorCommand($this->factors, $this->cipher)->status(['camille']);

    expect(WP_CLI::$lines)->not->toContain('Passkeys only:     a passkey or a recovery code completes sign-in.')
        ->and(WP_CLI::$lines)->toContain('Codes by email:    set up.');
});

it('warns when the key cannot be read here', function (): void {
    $this->factors->saveTotp(7, 'v1:from-another-installation', 1);

    twoFactorCommand($this->factors, $this->cipher)->status(['camille']);

    expect(WP_CLI::$warnings)->toBe(['The authenticator key cannot be decrypted with the keys of this installation.']);
});

it('removes the second factor and lifts its lockout', function (): void {
    $attempts = new InMemoryAttemptStore;
    $subject = (new DeriveSubjects(TWO_FACTOR_CLI_SECRET))->forSecondFactor(7);
    $attempts->recordFailure($subject, 100, 1000);
    $attempts->lock($subject, 500, 1, false);
    $this->factors->saveTotp(7, 'v1:sealed', 1);

    twoFactorCommand($this->factors, $this->cipher, $attempts, $this->events)->reset(['camille']);

    expect($this->factors->totpSecret(7))->toBeNull()
        ->and($this->events->heard)->toBe([['disabled', 7, true]])
        ->and($attempts->lockedUntil([$subject], 100))->toBeNull()
        ->and(WP_CLI::$successes)->toBe(['Second factor of camille removed.']);
});

it('ends the sessions of the account whose second factor it removes', function (): void {
    $this->factors->saveTotp(7, 'v1:sealed', 1);
    Login::$sessions = ['session-1', 'session-2'];

    twoFactorCommand($this->factors, $this->cipher)->reset(['camille']);

    expect(Login::$sessions)->toBe([]);
});

it('ends no session when it does not know the user', function (): void {
    Login::$sessions = ['session-1'];

    expect(fn () => twoFactorCommand($this->factors, $this->cipher)->reset(['nobody']))->toThrow(CliHalt::class)
        ->and(Login::$sessions)->toBe(['session-1']);
});

it('still removes the second factor when the counters cannot be reached', function (): void {
    $this->factors->saveTotp(7, 'v1:sealed', 1);

    twoFactorCommand($this->factors, $this->cipher, new ExplodingAttemptStore)->reset(['camille']);

    expect($this->factors->totpSecret(7))->toBeNull()
        ->and(WP_CLI::$warnings[0])->toStartWith('The attempt counter could not be cleared: ');
});

it('stops on a user it does not know', function (string $user): void {
    expect(fn () => twoFactorCommand($this->factors, $this->cipher)->reset([$user]))->toThrow(CliHalt::class, 'No such user');
})->with(['', 'nobody', '99']);

it('registers under wp portcullis 2fa, and only under WP-CLI', function (): void {
    $code = <<<'PHP'
        $command = new Pollora\Portcullis\Adapter\In\WordPress\Cli\TwoFactorCommand(
            new Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore,
            new Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher(null),
            new Pollora\Portcullis\Tests\Support\InMemoryAttemptStore,
            new Pollora\Portcullis\Application\Service\DeriveSubjects(str_repeat('a', 32)),
            new Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents,
            new Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods(new Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar),
            new Pollora\Portcullis\Application\Service\ImportLegacyFactors(
                new Pollora\Portcullis\Adapter\Out\WordPress\TwoFactorPluginFactors,
                new Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore,
                new Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher(null),
                new Pollora\Portcullis\Tests\Support\FrozenClock(1),
            ),
        );
        $command::register($command);
        echo count(WP_CLI::$commands), ' ';
        define('WP_CLI', true);
        $command::register($command);
        echo implode(',', array_keys(WP_CLI::$commands));
        PHP;

    expect(runInSubprocess($code)['stdout'])->toBe('0 portcullis 2fa');
});

it('is wired at boot under WP-CLI, with or without the brute-force protection', function (string $throttle): void {
    $code = <<<PHP
        define('WP_CLI', true);
        define('PORTCULLIS_THROTTLE_ENABLED', {$throttle});
        \$GLOBALS['wpdb'] = new wpdb;
        Pollora\Portcullis\Portcullis::boot();
        echo implode(',', array_keys(WP_CLI::\$commands));
        PHP;

    expect(runInSubprocess($code)['stdout'])->toBe('portcullis,hidden-login,portcullis passwordless,portcullis 2fa');
})->with(['true', 'false']);

it('lifts the second factor lockout along with the login one', function (): void {
    $attempts = new InMemoryAttemptStore;
    $subjects = new DeriveSubjects(TWO_FACTOR_CLI_SECRET);
    $subject = $subjects->forSecondFactor(7);
    $command = new PortcullisCommand(
        new InMemorySlugProvider(null),
        store: $attempts,
        subjects: $subjects,
        clock: new FrozenClock,
    );

    foreach (['camille', 'camille@example.test', $subject->hexKey()] as $value) {
        $attempts->recordFailure($subject, 100, 1000);
        $attempts->lock($subject, 500, 1, false);

        $command->unlock([$value]);

        expect($attempts->lockedUntil([$subject], 100))->toBeNull();
    }
});

it('lifts a lockout and keeps the second factor', function (): void {
    $attempts = new InMemoryAttemptStore;
    $subject = (new DeriveSubjects(TWO_FACTOR_CLI_SECRET))->forSecondFactor(7);
    $attempts->recordFailure($subject, 100, 1000);
    $attempts->lock($subject, 500, 1, false);
    $this->factors->saveTotp(7, 'v1:sealed', 1);

    twoFactorCommand($this->factors, $this->cipher, $attempts)->unlock(['camille']);

    expect($attempts->lockedUntil([$subject], 100))->toBeNull()
        ->and($this->factors->totpSecret(7))->toBe('v1:sealed')
        ->and(WP_CLI::$successes)->toBe(['Wrong codes of camille forgotten.']);
});

it('fails when the lockout cannot be lifted', function (): void {
    expect(fn () => twoFactorCommand($this->factors, $this->cipher, new ExplodingAttemptStore)->unlock(['camille']))
        ->toThrow(CliHalt::class, 'The attempt counter could not be cleared: ');
});

it('names the added method of an account, and says when it is not registered', function (): void {
    $this->factors->enableMethod(7, 'sms');
    twoFactorCommand($this->factors, $this->cipher)->status(['camille']);

    expect(WP_CLI::$lines)->toContain('Added method:      sms, not registered.');

    $method = new FakeSecondFactorMethod;
    add_filter('pollora/portcullis/second_factor_methods', fn (): array => [$method]);
    twoFactorCommand($this->factors, $this->cipher)->status(['camille']);

    expect(WP_CLI::$lines)->toContain('Added method:      sms.');

    twoFactorCommand($this->factors, $this->cipher)->reset(['camille']);

    expect($method->heard)->toBe([['forget', 7, '']]);
});
