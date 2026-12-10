<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * A second factor added by a plugin or a theme: a code by SMS, a hardware token
 * that types one, an approval elsewhere confirmed by a code.
 *
 * Register an instance with the `pollora/portcullis/second_factor_methods`
 * filter. It covers methods proven by something typed into one field.
 *
 * Portcullis keeps which method each account uses, limits the wrong answers,
 * and gives the account its recovery codes. An account whose method is no
 * longer registered is still asked for a second factor: only a recovery code,
 * or a reset, lets it in. An exception thrown here refuses the answer.
 */
interface SecondFactorMethod
{
    /**
     * Kept with each account that uses the method: it must not change. Lower
     * case letters, digits, `_` and `-`, 32 at most; `totp`, `email`,
     * `recovery_codes` and `passkey` are taken.
     */
    public function id(): string;

    /**
     * Short name shown to people, as plain text.
     */
    public function label(): string;

    /**
     * Whether the account can set the method up now, for instance because a
     * phone number is known for it.
     */
    public function isAvailableFor(int $userId): bool;

    /**
     * Called each time the field is about to be shown, to send what has to be
     * sent. It is for the method not to send again too soon, unless `$again`
     * says the person asked for it, and to limit how often it does then.
     *
     * @return string What the person has to do, as plain text.
     */
    public function prompt(int $userId, bool $again): string;

    /**
     * Whether `prompt()` sends something that the person can ask to receive again.
     */
    public function canResend(): bool;

    /**
     * Whether the answer proves the account, using it up when it is single-use.
     */
    public function verify(int $userId, string $answer): bool;

    /**
     * Erases what the method keeps about the account, once it stops using it.
     */
    public function forget(int $userId): void;
}
