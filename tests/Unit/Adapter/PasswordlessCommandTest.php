<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\Cli\PasswordlessCommand;
use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsWriterPort;
use Pollora\Portcullis\Tests\Support\CliHalt;
use Pollora\Portcullis\Tests\Support\FixedPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

/**
 * A fixed layer, and a database that keeps what is saved to it.
 */
final class PasswordlessLayers implements TwoFactorSettingsLayerPort, TwoFactorSettingsWriterPort
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(private readonly SettingSource $from, public array $values) {}

    public function source(): SettingSource
    {
        return $this->from;
    }

    /**
     * @return array<string, mixed>
     */
    public function section(): array
    {
        return $this->values;
    }

    public function save(array $settings): void
    {
        $this->values = array_merge($this->values, $settings);
    }
}

/**
 * @param  array<string, mixed>  $fixed
 */
function passwordlessCommand(PasswordlessLayers $database, array $fixed = [], bool $library = true): PasswordlessCommand
{
    $policy = new ResolveTwoFactorPolicy([new PasswordlessLayers(SettingSource::Environment, $fixed), $database]);

    return new PasswordlessCommand(
        $policy,
        new ChangeTwoFactorPolicy($policy, $database),
        new ReviewPasswordless($policy, new ScriptedPasskeyVerifier(available: $library), new FixedPasskeyRelyingParty(PasskeyRelyingParty::at('https://example.com/wp-login.php'))),
    );
}

beforeEach(function (): void {
    WP_CLI::reset();
});

it('says where it stands, and from where', function (array $stored, array $fixed, string $line): void {
    passwordlessCommand(new PasswordlessLayers(SettingSource::Database, $stored), $fixed)->status();

    expect(WP_CLI::$lines)->toBe([$line])
        ->and(WP_CLI::$warnings)->toBe([]);
})->with([
    'by default' => [['enabled' => true], [], 'Signing in with a passkey alone: off (default).'],
    'from the administration' => [['enabled' => true, 'passwordless' => true], [], 'Signing in with a passkey alone: on (saved from the administration).'],
    'from the environment' => [['enabled' => true], ['passwordless' => true], 'Signing in with a passkey alone: on (set by a constant or an environment variable).'],
]);

it('names the file as a source', function (): void {
    $policy = new ResolveTwoFactorPolicy([new PasswordlessLayers(SettingSource::File, ['enabled' => true, 'passwordless' => false])]);
    $command = new PasswordlessCommand($policy, new ChangeTwoFactorPolicy($policy, new PasswordlessLayers(SettingSource::Database, [])), new ReviewPasswordless($policy));

    $command->status();

    expect(WP_CLI::$lines)->toBe(['Signing in with a passkey alone: off (set in the configuration file).']);
});

it('warns of what keeps it from working', function (array $stored, bool $library, string $warning): void {
    passwordlessCommand(new PasswordlessLayers(SettingSource::Database, $stored), library: $library)->status();

    expect(WP_CLI::$warnings)->toBe([$warning]);
})->with([
    'second factor off' => [['passwordless' => true], true, 'It is on, but the second factor is off: it does nothing until that is on.'],
    'passkeys not allowed' => [['enabled' => true, 'passwordless' => true, 'methods' => ['email']], true, 'It is on, but passkeys are not allowed: it does nothing until they are.'],
    'library missing' => [['enabled' => true, 'passwordless' => true], false, 'It is on, but the WebAuthn library is missing: composer require web-auth/webauthn-lib.'],
]);

it('says when browsers cannot be offered passkeys at this address', function (): void {
    $policy = new ResolveTwoFactorPolicy([new PasswordlessLayers(SettingSource::Database, ['enabled' => true, 'passwordless' => true])]);
    (new PasswordlessCommand($policy, new ChangeTwoFactorPolicy($policy, new PasswordlessLayers(SettingSource::Database, [])), new ReviewPasswordless($policy, new ScriptedPasskeyVerifier, new FixedPasskeyRelyingParty(null))))->status();

    expect(WP_CLI::$warnings)->toBe(['It is on, but browsers only offer passkeys over HTTPS, under a domain name.']);
});

it('turns it on and off, with no proof asked', function (): void {
    $saved = new PasswordlessLayers(SettingSource::Database, ['enabled' => true]);
    $command = passwordlessCommand($saved);

    $command->on();

    expect($saved->values)->toBe(['enabled' => true, 'passwordless' => true])
        ->and(WP_CLI::$successes)->toBe(['Signing in with a passkey alone is on.']);

    $command->off();

    expect($saved->values)->toBe(['enabled' => true, 'passwordless' => false])
        ->and(WP_CLI::$successes)->toBe(['Signing in with a passkey alone is on.', 'Signing in with a passkey alone is off.']);
});

it('does not turn it on without the second factor and passkeys', function (array $stored): void {
    $saved = new PasswordlessLayers(SettingSource::Database, $stored);
    $command = passwordlessCommand($saved);

    expect(fn () => $command->on())->toThrow(CliHalt::class, 'It needs the second factor to be on, with passkeys among its methods.')
        ->and($saved->values)->toBe($stored);
})->with([
    'second factor off' => [[]],
    'passkeys not allowed' => [['enabled' => true, 'methods' => ['email']]],
]);

it('leaves it to the constant, the environment or the file when they fix it', function (): void {
    expect(fn () => passwordlessCommand(new PasswordlessLayers(SettingSource::Database, ['enabled' => true]), ['passwordless' => true])->off())->toThrow(CliHalt::class, 'It is set by a constant, an environment variable or the configuration file: change it there.');
});

it('registers under wp portcullis passwordless, and only under WP-CLI', function (): void {
    $code = <<<'PHP'
        $policy = new Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy([]);
        $command = new Pollora\Portcullis\Adapter\In\WordPress\Cli\PasswordlessCommand(
            $policy,
            new Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy($policy, new Pollora\Portcullis\Adapter\Out\WordPress\StoredTwoFactorSettings),
            new Pollora\Portcullis\Application\Service\ReviewPasswordless($policy),
        );
        $command::register($command);
        echo count(WP_CLI::$commands), ' ';
        define('WP_CLI', true);
        $command::register($command);
        echo implode(',', array_keys(WP_CLI::$commands));
        PHP;

    expect(runInSubprocess($code)['stdout'])->toBe('0 portcullis passwordless');
});
