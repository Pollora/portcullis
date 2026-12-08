<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\Cli\TwoFactorCommand;
use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\TwoFactorPluginFactors;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\ImportLegacyFactors;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Model\ImportOutcome;
use Pollora\Portcullis\Tests\Support\CliHalt;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\UserMeta;
use Pollora\Portcullis\Tests\Support\Wp;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

const IMPORT_SECRET = 'a-secret-long-enough-to-take-factors-over';

const RFC_VECTOR = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

beforeEach(function (): void {
    Wp::reset();
    UserMeta::reset();
    WP_CLI::reset();
    $this->factors = new InMemorySecondFactorStore;
    $this->cipher = new SodiumSecretCipher(IMPORT_SECRET);
    $this->import = new ImportLegacyFactors(new TwoFactorPluginFactors, $this->factors, $this->cipher, new FrozenClock(3_000_000));
});

/**
 * What the Two Factor plugin keeps about an account.
 *
 * @param  array<mixed>  $providers
 * @param  array<string, mixed>  $meta
 */
function pluginAccount(int $id, string $login, array $providers, array $meta = []): void
{
    Wp::$usersById[$id] = new WP_User($id, $login);

    foreach (['_two_factor_enabled_providers' => $providers] + $meta as $key => $value) {
        UserMeta::$rows[$id][$key] = [$value];
    }
}

it('takes an authenticator app over, with its backup codes and the last code it used', function (): void {
    pluginAccount(7, 'ada', ['Two_Factor_Totp', 'Two_Factor_Email', 'Two_Factor_Backup_Codes'], [
        '_two_factor_totp_key' => RFC_VECTOR,
        '_two_factor_totp_last_successful_login' => '3000030',
        '_two_factor_backup_codes' => ['first', 'second'],
    ]);

    expect($this->import->import())->toBe([7 => ImportOutcome::App])
        ->and($this->cipher->open((string) $this->factors->totpSecret(7), 7))->toBe(RFC_VECTOR)
        ->and($this->factors->lastTotpStep(7))->toBe(100001)
        ->and($this->factors->recoveryCodeHashes(7))->toBe(['first', 'second'])
        ->and($this->factors->usesEmail(7))->toBeFalse();
});

it('does not leave the first period at nothing when the plugin never saw a code', function (string $used): void {
    pluginAccount(7, 'ada', ['Two_Factor_Totp'], ['_two_factor_totp_key' => RFC_VECTOR, '_two_factor_totp_last_successful_login' => $used]);

    $this->import->import();

    expect($this->factors->lastTotpStep(7))->toBe(99998);
})->with(['never' => '', 'long ago' => '60']);

it('takes codes by email over for who had nothing else', function (): void {
    pluginAccount(7, 'ada', ['Two_Factor_Email', 'Two_Factor_Backup_Codes'], ['_two_factor_backup_codes' => ['only']]);

    expect($this->import->import())->toBe([7 => ImportOutcome::Email])
        ->and($this->factors->usesEmail(7))->toBeTrue()
        ->and($this->factors->recoveryCodeHashes(7))->toBe(['only']);
});

it('leaves backup codes behind when the plugin no longer asked for them', function (): void {
    pluginAccount(7, 'ada', ['Two_Factor_Email'], ['_two_factor_backup_codes' => ['stale']]);

    $this->import->import();

    expect($this->factors->recoveryCodeHashes(7))->toBe([]);
});

it('does what the plugin did with providers withdrawn site-wide', function (array $allowed, ImportOutcome $outcome): void {
    update_option('two_factor_enabled_providers', $allowed);
    pluginAccount(7, 'ada', ['Two_Factor_Totp'], ['_two_factor_totp_key' => RFC_VECTOR]);

    expect($this->import->import())->toBe([7 => $outcome]);
})->with([
    'still allowed' => [['Two_Factor_Totp'], ImportOutcome::App],
    'all withdrawn: email' => [['Two_Factor_Email'], ImportOutcome::Email],
]);

it('refuses an account it would weaken, and writes nothing for it', function (array $providers, array $meta, ImportOutcome $outcome): void {
    pluginAccount(7, 'ada', $providers, $meta);

    expect($this->import->import())->toBe([7 => $outcome])
        ->and($outcome->isRefusal())->toBeTrue()
        ->and($this->factors->hasSecondFactor(7))->toBeFalse()
        ->and($this->factors->recoveryCodeHashes(7))->toBe([]);
})->with([
    'backup codes only' => [['Two_Factor_Backup_Codes'], ['_two_factor_backup_codes' => ['only']], ImportOutcome::BackupCodesOnly],
    'no key' => [['Two_Factor_Totp'], [], ImportOutcome::UnreadableKey],
    'a short key' => [['Two_Factor_Totp'], ['_two_factor_totp_key' => 'GEZDGNBV'], ImportOutcome::UnreadableKey],
    'a hardware key' => [['Two_Factor_FIDO_U2F'], [], ImportOutcome::UnknownMethod],
]);

it('ignores accounts the plugin asks nothing of, and leaves protected ones alone', function (): void {
    pluginAccount(7, 'ada', []);
    pluginAccount(8, 'bob', ['Two_Factor_Totp'], ['_two_factor_totp_key' => RFC_VECTOR]);
    Wp::$usersById[9] = new WP_User(9, 'cleo');
    $this->factors->enableEmail(8);

    expect($this->import->import())->toBe([8 => ImportOutcome::AlreadyProtected])
        ->and($this->factors->totpSecret(8))->toBeNull();
});

it('writes nothing on a dry run', function (): void {
    pluginAccount(7, 'ada', ['Two_Factor_Totp', 'Two_Factor_Backup_Codes'], ['_two_factor_totp_key' => RFC_VECTOR, '_two_factor_backup_codes' => ['a']]);
    pluginAccount(8, 'bob', ['Two_Factor_Email']);

    expect($this->import->import(true))->toBe([7 => ImportOutcome::App, 8 => ImportOutcome::Email])
        ->and($this->factors->hasSecondFactor(7))->toBeFalse()
        ->and($this->factors->hasSecondFactor(8))->toBeFalse()
        ->and($this->factors->recoveryCodeHashes(7))->toBe([]);
});

it('stops before the first account without an encryption key', function (): void {
    pluginAccount(7, 'ada', ['Two_Factor_Email']);
    $import = new ImportLegacyFactors(new TwoFactorPluginFactors, $this->factors, new SodiumSecretCipher(null), new FrozenClock(1));

    expect(fn () => $import->import())->toThrow(MissingEncryptionKeyException::class)
        ->and($this->factors->hasSecondFactor(7))->toBeFalse();
});

function importCommand(InMemorySecondFactorStore $factors, ImportLegacyFactors $import): TwoFactorCommand
{
    return new TwoFactorCommand($factors, new SodiumSecretCipher(IMPORT_SECRET), new InMemoryAttemptStore, new DeriveSubjects(IMPORT_SECRET), new RecordingSecondFactorEvents, new FilteredSecondFactorMethods(new WordPressHookRegistrar), $import);
}

it('reports what it took over and what to do next', function (array $options, array $lines, string $success): void {
    pluginAccount(7, 'ada', ['Two_Factor_Totp'], ['_two_factor_totp_key' => RFC_VECTOR]);
    pluginAccount(8, 'bob', ['Two_Factor_Email']);
    pluginAccount(9, 'cleo', ['Two_Factor_Email']);

    importCommand($this->factors, $this->import)->import([], $options);

    expect(WP_CLI::$lines)->toBe($lines)
        ->and(WP_CLI::$successes)->toBe([$success])
        ->and(WP_CLI::$warnings)->toBe([])
        ->and($this->factors->hasSecondFactor(7))->toBe($options === []);
})->with([
    'for real' => [[], ['Authenticator apps:     1 taken over.', 'Codes by email:         2 taken over.', 'Already protected here: 0.'], 'Done. Deactivate the Two Factor plugin, check you can sign in, then delete it: that erases the keys it kept unencrypted.'],
    'dry run' => [['dry-run' => true], ['Authenticator apps:     1 to take over.', 'Codes by email:         2 to take over.', 'Already protected here: 0.'], 'Every account can be taken over. Run it again without --dry-run.'],
]);

it('fails, naming who would be left with a password alone', function (): void {
    pluginAccount(7, 'ada', ['Two_Factor_Backup_Codes'], ['_two_factor_backup_codes' => ['a']]);
    pluginAccount(8, 'bob', ['Two_Factor_Totp']);
    pluginAccount(9, 'cleo', ['Two_Factor_Dummy']);

    expect(fn () => importCommand($this->factors, $this->import)->import())->toThrow(CliHalt::class, '3 account(s) above would be left with their password alone.')
        ->and(WP_CLI::$warnings)->toBe(['ada: only has backup codes.', 'bob: the authenticator key cannot be used.', 'cleo: uses a method that cannot be taken over.'])
        ->and(WP_CLI::$successes)->toBe([]);
});

it('says why nothing can be taken over without a key', function (): void {
    pluginAccount(7, 'ada', ['Two_Factor_Email']);
    $import = new ImportLegacyFactors(new TwoFactorPluginFactors, $this->factors, new SodiumSecretCipher(null), new FrozenClock(1));

    expect(fn () => importCommand($this->factors, $import)->import())->toThrow(CliHalt::class)
        ->and(WP_CLI::$lines)->toBe([]);
});

it('says so when no account uses the plugin', function (): void {
    importCommand($this->factors, $this->import)->import();

    expect(WP_CLI::$successes)->toBe(['Nothing to take over: no account uses the Two Factor plugin.'])
        ->and(WP_CLI::$lines)->toBe([]);
});
