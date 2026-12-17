<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Cli;

use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Domain\Exception\RefusedPolicyChangeException;
use Pollora\Portcullis\Domain\Model\PasswordlessProblem;
use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use Pollora\Portcullis\Domain\Model\SettingSource;
use WP_CLI;

/**
 * Turns the sign-in with a passkey alone on and off from a terminal.
 *
 * Whoever holds a shell is trusted as much as an administrator who proved who
 * they are: no code is asked. The same rules apply otherwise, so a setting fixed
 * by a constant, the environment or the configuration file is not overridden.
 */
final class PasswordlessCommand
{
    public function __construct(
        private readonly ResolveTwoFactorPolicy $policy,
        private readonly ChangeTwoFactorPolicy $change,
        private readonly ReviewPasswordless $review,
    ) {}

    /**
     * Registers `wp portcullis passwordless`, when running under WP-CLI.
     */
    public static function register(self $command): void
    {
        if (! defined('WP_CLI') || ! WP_CLI) {
            return;
        }

        WP_CLI::add_command('portcullis passwordless', $command);
    }

    /**
     * Tells whether signing in with a passkey alone is on, where that is set, and what keeps it from working.
     *
     * ## EXAMPLES
     *
     *     wp portcullis passwordless status
     *
     * @subcommand status
     */
    public function status(): void
    {
        $resolved = $this->policy->resolve();

        WP_CLI::line(sprintf('Signing in with a passkey alone: %s (%s).', $resolved->passwordless ? 'on' : 'off', self::where($resolved->passwordlessSource)));

        foreach ($this->review->problems() as $problem) {
            WP_CLI::warning(self::explain($problem));
        }
    }

    /**
     * Turns signing in with a passkey alone on.
     *
     * Needs the second factor on, with passkeys among its methods.
     *
     * ## EXAMPLES
     *
     *     wp portcullis passwordless on
     *
     * @subcommand on
     */
    public function on(): void
    {
        $this->set(true);
        WP_CLI::success('Signing in with a passkey alone is on.');
    }

    /**
     * Turns signing in with a passkey alone off. Passwords and codes work as before.
     *
     * ## EXAMPLES
     *
     *     wp portcullis passwordless off
     *
     * @subcommand off
     */
    public function off(): void
    {
        $this->set(false);
        WP_CLI::success('Signing in with a passkey alone is off.');
    }

    private function set(bool $on): void
    {
        try {
            $this->change->change([ResolveTwoFactorPolicy::PASSWORDLESS => $on], [], true, [], static fn (): null => null);
        } catch (RefusedPolicyChangeException $refusedPolicyChangeException) {
            WP_CLI::error(match ($refusedPolicyChangeException->reason) {
                PolicyRefusal::Locked => 'It is set by a constant, an environment variable or the configuration file: change it there.',
                default => 'It needs the second factor to be on, with passkeys among its methods.',
            });
        }
    }

    private static function where(SettingSource $source): string
    {
        return match ($source) {
            SettingSource::Environment => 'set by a constant or an environment variable',
            SettingSource::File => 'set in the configuration file',
            SettingSource::Database => 'saved from the administration',
            SettingSource::Default => 'default',
        };
    }

    private static function explain(PasswordlessProblem $problem): string
    {
        return match ($problem) {
            PasswordlessProblem::SecondFactorOff => 'It is on, but the second factor is off: it does nothing until that is on.',
            PasswordlessProblem::PasskeysNotAllowed => 'It is on, but passkeys are not allowed: it does nothing until they are.',
            PasswordlessProblem::LibraryMissing => 'It is on, but the WebAuthn library is missing: composer require web-auth/webauthn-lib.',
            PasswordlessProblem::NoSecureDomain => 'It is on, but browsers only offer passkeys over HTTPS, under a domain name.',
        };
    }
}
