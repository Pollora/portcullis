<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Closure;
use Pollora\Portcullis\Domain\Model\EnrolmentStanding;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\CodeMethodEventsPort;
use Pollora\Portcullis\Port\Out\EmailCodeSenderPort;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Throwable;
use WP_User;

/**
 * Tells the host, through an action, and the account owner, by email.
 *
 * The emails carry no key and no link, and only the one asked for at sign-in
 * carries a code, which reaches no action and no log.
 */
final class WordPressSecondFactorEvents implements CodeMethodEventsPort, EmailCodeSenderPort, SecondFactorEventsPort
{
    /**
     * Below this many recovery codes, the email asks for new ones.
     */
    private const int FEW_CODES = 3;

    public function __construct(private readonly HookRegistrarPort $hooks) {}

    public function send(int $userId, string $code, int $minutes): bool
    {
        try {
            return $this->mail($userId, 'sign_in_code', static fn (): array => [
                __('Your sign-in code', 'portcullis'),
                /* translators: %s: code of six digits */
                sprintf(__('Your sign-in code: %s', 'portcullis'), $code)
                    ."\n\n".sprintf(
                        /* translators: %d: number of minutes */
                        _n('It works once, for %d minute.', 'It works once, for %d minutes.', $minutes, 'portcullis'),
                        $minutes,
                    )
                    ."\n\n".__('If you are not signing in, someone knows your password: change it.', 'portcullis'),
            ], false);
        } catch (Throwable $throwable) {
            // Not its message, which may quote the email and its code.
            error_log('[portcullis] A sign-in code could not be sent: '.$throwable::class);

            return false;
        }
    }

    public function enabled(int $userId, bool $byEmail = false, ?string $method = null): void
    {
        $this->quietly(function () use ($userId, $byEmail, $method): void {
            $this->hooks->doAction('pollora/portcullis/second_factor_enabled', $userId, match (true) {
                $method === TwoFactorPolicy::PASSKEY => 'passkey',
                $method !== null => 'added',
                $byEmail => 'email',
                default => 'totp',
            });
            $this->mail($userId, 'enabled', static fn (): array => [
                $method === TwoFactorPolicy::PASSKEY ? __('A passkey was added', 'portcullis') : __('Two-factor authentication is on', 'portcullis'),
                match (true) {
                    $method === TwoFactorPolicy::PASSKEY => __('A new passkey can now confirm your sign-ins.', 'portcullis'),
                    /* translators: %s: name of a second factor method */
                    $method !== null => sprintf(__('%s now protects your account.', 'portcullis'), $method),
                    $byEmail => __('Codes sent by email now protect your account.', 'portcullis'),
                    default => __('An authenticator app now protects your account.', 'portcullis'),
                },
            ]);
        });
    }

    public function disabled(int $userId, bool $byOperator): void
    {
        $this->quietly(function () use ($userId, $byOperator): void {
            $this->hooks->doAction('pollora/portcullis/second_factor_disabled', $userId, $byOperator);
            $this->mail($userId, 'disabled', static fn (): array => [
                __('Two-factor authentication is off', 'portcullis'),
                $byOperator
                    ? __('An administrator removed two-factor authentication from your account.', 'portcullis')
                    : __('Two-factor authentication was turned off for your account.', 'portcullis'),
            ]);
        });
    }

    public function codeMethodRemoved(int $userId, string $method): void
    {
        $this->quietly(function () use ($userId, $method): void {
            $this->hooks->doAction('pollora/portcullis/second_factor_method_removed', $userId, $method);
            $this->mail($userId, 'method_removed', static fn (): array => [
                __('Your account now signs in with passkeys', 'portcullis'),
                match ($method) {
                    'email' => __('Codes are no longer sent by email: your passkeys, or a recovery code, now confirm your sign-ins.', 'portcullis'),
                    'added' => __('Your second factor was removed: your passkeys, or a recovery code, now confirm your sign-ins.', 'portcullis'),
                    default => __('Your authenticator app was removed: your passkeys, or a recovery code, now confirm your sign-ins.', 'portcullis'),
                },
            ]);
        });
    }

    public function recoveryCodesRenewed(int $userId): void
    {
        $this->quietly(function () use ($userId): void {
            $this->hooks->doAction('pollora/portcullis/second_factor_recovery_codes_renewed', $userId);
            $this->mail($userId, 'recovery_codes_renewed', static fn (): array => [
                __('New recovery codes', 'portcullis'),
                __('New recovery codes were created for your account. The old ones no longer work.', 'portcullis'),
            ]);
        });
    }

    public function recoveryCodeUsed(int $userId, int $remaining): void
    {
        $this->quietly(function () use ($userId, $remaining): void {
            $this->hooks->doAction('pollora/portcullis/second_factor_recovery_code_used', $userId, $remaining);
            $this->mail($userId, 'recovery_code_used', static function () use ($remaining): array {
                /* translators: %d: number of recovery codes */
                $text = __('A recovery code of your account was used.', 'portcullis').' '.sprintf(_n('%d recovery code left.', '%d recovery codes left.', $remaining, 'portcullis'), $remaining);

                if ($remaining <= self::FEW_CODES) {
                    $text .= ' '.__('Create new ones from your account security screen before you run out.', 'portcullis');
                }

                return [__('A recovery code was used', 'portcullis'), $text];
            });
        });
    }

    public function lockedOut(int $userId, int $lockedUntil, bool $long): void
    {
        $this->quietly(function () use ($userId, $lockedUntil, $long): void {
            // Same shape as the login lockouts, so that one pattern reads both.
            error_log(sprintf(
                '[portcullis] lockout scope=second_factor user=%d until=%s tier=%s',
                $userId,
                gmdate('Y-m-d\TH:i:s\Z', $lockedUntil),
                $long ? 'long' : 'regular',
            ));

            $this->hooks->doAction('pollora/portcullis/second_factor_locked_out', $userId, $lockedUntil, $long);
            $this->mail($userId, 'locked_out', static fn (): array => [
                __('Too many wrong codes', 'portcullis'),
                /* translators: %s: date and time */
                sprintf(__('The second check of your account failed too many times. It is on hold until %s (UTC). Whoever tried already knows your password, or is using your session.', 'portcullis'), gmdate('Y-m-d H:i', $lockedUntil)),
            ]);
        });
    }

    public function reminder(int $userId, EnrolmentStanding $standing, int $daysLeft): bool
    {
        $sent = false;

        $this->quietly(function () use ($userId, $standing, $daysLeft, &$sent): void {
            $sent = $this->mail($userId, 'reminder', static function () use ($standing, $daysLeft): array {
                $when = match ($standing) {
                    EnrolmentStanding::Optional => __('It is not compulsory for your account, and it is strongly advised.', 'portcullis'),
                    EnrolmentStanding::NotStarted => __('It will be asked of you at your next sign-in.', 'portcullis'),
                    /* translators: %d: number of days */
                    EnrolmentStanding::Counting => sprintf(_n('You have %d day left before it is compulsory.', 'You have %d days left before it is compulsory.', $daysLeft, 'portcullis'), $daysLeft),
                    EnrolmentStanding::Overdue => __('It is now compulsory: you will have to set it up at your next sign-in.', 'portcullis'),
                };

                return [
                    __('Set up your second factor', 'portcullis'),
                    __('An administrator asks you to protect your account with an authenticator app.', 'portcullis').' '.$when
                        ."\n\n".__('Sign in as you usually do, then open your profile and choose Account security.', 'portcullis'),
                ];
            }, false);

            if ($sent) {
                $this->hooks->doAction('pollora/portcullis/second_factor_reminder_sent', $userId);
            }
        });

        return $sent;
    }

    /**
     * @param  Closure(): array{string, string}  $write  Subject and text, called in the language of the owner.
     * @param  bool  $alert  Whether the email reports something the owner may not have done.
     */
    private function mail(int $userId, string $event, Closure $write, bool $alert = true): bool
    {
        $user = get_userdata($userId);

        if (! $user instanceof WP_User || $user->user_email === '') {
            return false;
        }

        $switched = switch_to_user_locale($userId);
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        [$subject, $text] = $write();
        $warning = $alert ? "\n\n".__('If it was not you, change your password and contact an administrator of the site.', 'portcullis') : '';
        $message = $text.$warning."\n\n".$site."\n".home_url('/')."\n";

        if ($switched) {
            restore_previous_locale();
        }

        $email = $this->hooks->applyFilters(
            'pollora/portcullis/second_factor_email',
            ['to' => $user->user_email, 'subject' => sprintf('[%s] %s', $site, $subject), 'message' => $message],
            $event,
            $userId,
        );

        // Anything but a complete email, `false` included, sends nothing.
        return is_array($email) && is_string($email['to'] ?? null) && is_string($email['subject'] ?? null) && is_string($email['message'] ?? null)
            && wp_mail($email['to'], $email['subject'], $email['message']);
    }

    /**
     * @param  Closure(): void  $tell
     */
    private function quietly(Closure $tell): void
    {
        try {
            $tell();
        } catch (Throwable $throwable) {
            error_log('[portcullis] A second factor notification failed: '.$throwable->getMessage());
        }
    }
}
