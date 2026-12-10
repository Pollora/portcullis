<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * What the installation asks of its accounts regarding a second factor.
 */
final readonly class TwoFactorPolicy
{
    public const int DEFAULT_GRACE_DAYS = 14;

    /**
     * Longest a browser can be spared the second step.
     */
    public const int MAX_TRUSTED_DAYS = 90;

    /**
     * Names under which the ways to pass the second step are configured. The
     * first two are always offered: no setting may leave an account without a
     * way in.
     */
    public const string TOTP = 'totp';

    public const string RECOVERY_CODES = 'recovery_codes';

    public const string EMAIL = 'email';

    public const array METHODS = [self::TOTP, self::RECOVERY_CODES, self::EMAIL];

    /**
     * Passkeys and security keys, added to the other second factor of an
     * account. Offered when no setting names the methods, and the WebAuthn
     * library is installed.
     */
    public const string PASSKEY = 'passkey';

    /**
     * Names no added method may take.
     */
    public const array BUILT_IN = [...self::METHODS, self::PASSKEY];

    /**
     * What the name of a method added by a plugin or a theme looks like.
     */
    public const string METHOD_NAME = '/^[a-z0-9_-]{1,32}$/D';

    /**
     * @param  bool  $enabled  Whether second factors are offered and asked for at all.
     * @param  list<string>  $requiredRoles  Roles whose accounts must set one up.
     * @param  int  $graceDays  Days an account may still sign in without one, from its first sign-in asked for it.
     * @param  bool  $emailCode  Whether accounts may choose codes sent by email.
     * @param  int  $trustedDays  Days a browser can be spared the second step, 0 for never.
     * @param  list<string>  $addedMethods  Added methods accounts may choose, by identifier.
     * @param  bool  $passkeys  Whether accounts may add passkeys.
     */
    public function __construct(
        public bool $enabled = false,
        public array $requiredRoles = [],
        public int $graceDays = self::DEFAULT_GRACE_DAYS,
        public bool $emailCode = false,
        public int $trustedDays = 0,
        public array $addedMethods = [],
        public bool $passkeys = false,
    ) {}

    /**
     * @return list<string> What accounts may set up.
     */
    public function methods(): array
    {
        $built = $this->emailCode ? self::METHODS : [self::TOTP, self::RECOVERY_CODES];

        return [...$built, ...($this->passkeys ? [self::PASSKEY] : []), ...$this->addedMethods];
    }

    /**
     * @param  list<string>  $roles  Roles of an account.
     */
    public function requires(array $roles): bool
    {
        return $this->enabled && array_intersect($roles, $this->requiredRoles) !== [];
    }

    /**
     * When an account whose grace started then must have set its second factor up.
     */
    public function deadline(int $graceStartedAt): int
    {
        return $graceStartedAt + max(0, $this->graceDays) * 86400;
    }
}
