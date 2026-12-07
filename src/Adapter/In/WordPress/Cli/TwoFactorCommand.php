<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Cli;

use Pollora\Portcullis\Application\Service\ClearAttempts;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\RemoveSecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\SecretCipherPort;
use RuntimeException;
use WP_CLI;
use WP_User;

/**
 * Inspects and removes the second factor of an account from a terminal.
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

        try {
            $this->clearAttempts($user->ID);
        } catch (RuntimeException $runtimeException) {
            WP_CLI::warning('The attempt counter could not be cleared: '.$runtimeException->getMessage());
        }

        WP_CLI::success(sprintf('Second factor of %s removed.', $user->user_login));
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
