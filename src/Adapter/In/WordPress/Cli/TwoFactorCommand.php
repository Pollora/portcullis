<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Cli;

use Pollora\Portcullis\Application\Service\AccountFactors;
use Pollora\Portcullis\Application\Service\ClearAttempts;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\ImportLegacyFactors;
use Pollora\Portcullis\Application\Service\RemoveSecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\ImportOutcome;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\SecretCipherPort;
use RuntimeException;
use WP_CLI;
use WP_Session_Tokens;
use WP_User;

/**
 * Inspects, removes and takes over second factors from a terminal.
 *
 * This is the way back for someone who lost both their phone and their recovery
 * codes.
 */
final class TwoFactorCommand
{
    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly SecretCipherPort $cipher,
        private readonly AttemptStorePort $attempts,
        private readonly DeriveSubjects $subjects,
        private readonly SecondFactorEventsPort $events,
        private readonly SecondFactorMethodsPort $methods,
        private readonly ImportLegacyFactors $legacy,
        private readonly ?PasskeyStorePort $passkeys = null,
    ) {}

    /**
     * Registers `wp portcullis 2fa`, when running under WP-CLI.
     */
    public static function register(self $command): void
    {
        if (! defined('WP_CLI') || ! WP_CLI) {
            return;
        }

        WP_CLI::add_command('portcullis 2fa', $command);
    }

    /**
     * Tells what an account has set up.
     *
     * ## OPTIONS
     *
     * <user>
     * : A user ID, login or email address.
     *
     * ## EXAMPLES
     *
     *     wp portcullis 2fa status admin
     *
     * @subcommand status
     *
     * @param  list<string>  $args  Positional arguments.
     */
    public function status(array $args): void
    {
        $user = $this->user($args[0] ?? '');
        $sealed = $this->factors->totpSecret($user->ID);

        WP_CLI::line('Authenticator app: '.($sealed === null ? 'not set up.' : 'set up.'));

        if ($this->factors->usesEmail($user->ID)) {
            WP_CLI::line('Codes by email:    set up.');
        }

        $method = $this->factors->method($user->ID);

        if ($method !== null) {
            WP_CLI::line('Added method:      '.$method.($this->methods->find($method) instanceof SecondFactorMethod ? '.' : ', not registered.'));
        }

        $keys = $this->passkeys?->passkeys($user->ID) ?? [];

        if ($keys !== []) {
            // The domain tells which keys work at this address.
            WP_CLI::line(sprintf('Passkeys:          %d: %s.', count($keys), implode(', ', array_map(static fn (Passkey $key): string => $key->name.' ('.$key->rpId.')', $keys))));
        }

        if ($this->passkeys instanceof PasskeyStorePort && (new AccountFactors($this->factors, $this->passkeys))->isPasskeyOnly($user->ID)) {
            // No method gives codes: a passkey or a recovery code signs the account in.
            WP_CLI::line('Passkeys only:     a passkey or a recovery code completes sign-in.');
        }

        WP_CLI::line(sprintf('Recovery codes:    %d left.', count($this->factors->recoveryCodeHashes($user->ID))));

        if ($sealed === null) {
            return;
        }

        try {
            $this->cipher->open($sealed, $user->ID);
        } catch (MissingEncryptionKeyException|UndecryptableSecretException $exception) {
            WP_CLI::warning($exception->getMessage());
        }
    }

    /**
     * Lifts the lockout of an account that typed too many wrong codes.
     *
     * Works when the brute-force protection is off, which the second factor
     * lockout does not depend on.
     *
     * ## OPTIONS
     *
     * <user>
     * : A user ID, login or email address.
     *
     * ## EXAMPLES
     *
     *     wp portcullis 2fa unlock admin
     *
     * @subcommand unlock
     *
     * @param  list<string>  $args  Positional arguments.
     */
    public function unlock(array $args): void
    {
        $user = $this->user($args[0] ?? '');

        try {
            $this->clearAttempts($user->ID);
        } catch (RuntimeException $runtimeException) {
            WP_CLI::error('The attempt counter could not be cleared: '.$runtimeException->getMessage());
        }

        WP_CLI::success(sprintf('Wrong codes of %s forgotten.', $user->user_login));
    }

    /**
     * Removes the second factor of an account, which then logs in with its password alone.
     *
     * Its sessions end too, as its trusted browsers do: a reset answers a lost
     * phone or a doubt about the account. Whoever wants a session again signs in,
     * and is asked to set a second factor up when a role of the account requires one.
     *
     * ## OPTIONS
     *
     * <user>
     * : A user ID, login or email address.
     *
     * ## EXAMPLES
     *
     *     wp portcullis 2fa reset admin
     *
     * @subcommand reset
     *
     * @param  list<string>  $args  Positional arguments.
     */
    public function reset(array $args): void
    {
        $user = $this->user($args[0] ?? '');

        (new RemoveSecondFactor($this->factors, $this->events, $this->methods))->remove($user->ID, byOperator: true);
        WP_Session_Tokens::get_instance($user->ID)->destroy_all();

        try {
            $this->clearAttempts($user->ID);
        } catch (RuntimeException $runtimeException) {
            WP_CLI::warning('The attempt counter could not be cleared: '.$runtimeException->getMessage());
        }

        WP_CLI::success(sprintf('Second factor of %s removed.', $user->user_login));
    }

    /**
     * Takes over the second factors set up with the Two Factor plugin.
     *
     * Authenticator keys and backup codes keep working, so nobody sets anything
     * up again. Nothing of the plugin is removed, and nobody is emailed.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Say what would be taken over, and write nothing.
     *
     * ## EXAMPLES
     *
     *     wp portcullis 2fa import --dry-run
     *
     * @subcommand import
     *
     * @param  list<string>  $args  Positional arguments.
     * @param  array<string, mixed>  $options  Named arguments.
     */
    public function import(array $args = [], array $options = []): void
    {
        $dryRun = (bool) ($options['dry-run'] ?? false);

        try {
            $outcomes = $this->legacy->import($dryRun);
        } catch (MissingEncryptionKeyException $missingEncryptionKeyException) {
            WP_CLI::error($missingEncryptionKeyException->getMessage());

            return;
        }

        if ($outcomes === []) {
            WP_CLI::success('Nothing to take over: no account uses the Two Factor plugin.');

            return;
        }

        $count = static fn (ImportOutcome $sought): int => count(array_filter($outcomes, static fn (ImportOutcome $outcome): bool => $outcome === $sought));
        $verb = $dryRun ? 'to take over' : 'taken over';

        WP_CLI::line(sprintf('Authenticator apps:     %d %s.', $count(ImportOutcome::App), $verb));
        WP_CLI::line(sprintf('Codes by email:         %d %s.', $count(ImportOutcome::Email), $verb));
        WP_CLI::line(sprintf('Already protected here: %d.', $count(ImportOutcome::AlreadyProtected)));

        $refused = array_filter($outcomes, static fn (ImportOutcome $outcome): bool => $outcome->isRefusal());

        foreach ($refused as $userId => $outcome) {
            $user = get_user_by('id', $userId);

            WP_CLI::warning(sprintf('%s: %s', $user instanceof WP_User ? $user->user_login : '#'.$userId, match ($outcome) {
                ImportOutcome::BackupCodesOnly => 'only has backup codes.',
                ImportOutcome::UnreadableKey => 'the authenticator key cannot be used.',
                default => 'uses a method that cannot be taken over.',
            }));
        }

        if ($refused !== []) {
            WP_CLI::error(sprintf('%d account(s) above would be left with their password alone. Have them set up an authenticator app in the Two Factor plugin, then run this again, before deactivating it.', count($refused)));

            return;
        }

        WP_CLI::success($dryRun
            ? 'Every account can be taken over. Run it again without --dry-run.'
            : 'Done. Deactivate the Two Factor plugin, check you can sign in, then delete it: that erases the keys it kept unencrypted.');
    }

    private function clearAttempts(int $userId): void
    {
        (new ClearAttempts($this->attempts))->clear([$this->subjects->forSecondFactor($userId)]);
    }

    private function user(string $value): WP_User
    {
        $value = trim($value);
        $user = false;

        if ($value !== '') {
            $user = ctype_digit($value) ? get_user_by('id', (int) $value) : false;
            $user = $user ?: get_user_by('login', $value);
            $user = $user ?: get_user_by('email', $value);
        }

        if (! $user instanceof WP_User) {
            WP_CLI::error('No such user: give a user ID, login or email address.');

            exit(1);
        }

        return $user;
    }
}
