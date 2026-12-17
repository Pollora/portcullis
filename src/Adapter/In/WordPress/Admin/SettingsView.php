<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use InvalidArgumentException;
use Pollora\Portcullis\Adapter\In\WordPress\Account;
use Pollora\Portcullis\Adapter\In\WordPress\PasswordlessProblemText;
use Pollora\Portcullis\Adapter\In\WordPress\SecurityScreen;
use Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\Network;
use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ResolveLoginSlug;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Domain\Exception\InvalidLoginSlugException;
use Pollora\Portcullis\Domain\Exception\PasskeysStillNeededException;
use Pollora\Portcullis\Domain\Exception\RefusedPolicyChangeException;
use Pollora\Portcullis\Domain\Model\IgnoredSetting;
use Pollora\Portcullis\Domain\Model\LoginSlug;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use Pollora\Portcullis\Domain\Model\ResolvedTwoFactorPolicy;
use Pollora\Portcullis\Domain\Model\ScopePolicy;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Domain\Model\SubjectScope;
use Pollora\Portcullis\Domain\Model\ThrottlePolicy;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\AccountDirectoryPort;
use Pollora\Portcullis\Port\Out\PasskeyOnlyAccountsPort;
use Pollora\Portcullis\Port\Out\PasskeyRelyingPartyPort;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;
use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;
use Pollora\Portcullis\Port\Out\SlugProviderPort;
use Pollora\Portcullis\Port\Out\ThrottleSettingsPort;
use WP_User;

/**
 * What the settings screen shows, in the words of the person reading it.
 *
 * Every sentence is written here, so that the script holds none and the
 * translations of the package cover the screen.
 */
final class SettingsView
{
    /** How many accounts of passkeys alone a sentence names. */
    private const int NAMED_ACCOUNTS = 5;

    /**
     * @param  PasskeyOnlyAccountsPort|null  $passkeyOnly  Finds the accounts that sign in with passkeys alone.
     */
    public function __construct(
        private readonly ResolveTwoFactorPolicy $policy,
        private readonly AccountDirectoryPort $accounts,
        private readonly SecondFactorStorePort $factors,
        private readonly ThrottleSettingsPort $throttle,
        private readonly SlugProviderPort $slug,
        private readonly ?SecondFactorMethodsPort $methods = null,
        private readonly ?PasskeyVerifierPort $passkeys = null,
        private readonly ?PasskeyRelyingPartyPort $relyingParty = null,
        private readonly ?PasskeyOnlyAccountsPort $passkeyOnly = null,
    ) {}

    /**
     * The fixed words of the screen.
     *
     * @return array<string, string>
     */
    public static function strings(): array
    {
        return [
            'twoFactor' => __('Two-factor authentication', 'portcullis'),
            'settings' => __('Settings', 'portcullis'),
            'enabled' => __('Ask for a second factor at sign-in', 'portcullis'),
            'enabledHelp' => __('Accounts can then set one up, and are asked for its code.', 'portcullis'),
            'roles' => __('Required for', 'portcullis'),
            'rolesHelp' => __('Accounts with one of these roles must set a second factor up.', 'portcullis'),
            'grace' => __('Days before it is compulsory', 'portcullis'),
            'graceHelp' => __('Counted from the first sign-in that asks for it. A change also applies to the accounts already counting down.', 'portcullis'),
            'email' => __('Also allow codes by email', 'portcullis'),
            'emailHelp' => __('Weaker than an app: whoever reads the mailbox can sign in. Accounts that already use it keep it.', 'portcullis'),
            'passkey' => __('Allow passkeys', 'portcullis'),
            'passkeyHelp' => __('People with a second factor can add passkeys, then confirm their sign-in with a fingerprint, face or device PIN.', 'portcullis'),
            'addedHelp' => __('Added by a plugin or the theme. Accounts that already use it keep it.', 'portcullis'),
            'trusted' => __('Days a browser can be trusted', 'portcullis'),
            'passwordless' => __('Allow signing in with a passkey alone', 'portcullis'),
            'passwordlessHelp' => __('The login screen offers a button, and a passkey signs in without a login, a password or a code: it is two factors in one gesture. Only passkeys kept by the device itself work, and passwords keep working.', 'portcullis'),
            'trustedHelp' => __('Lets people skip the code on a browser they choose to trust. 0 asks for it at every sign-in.', 'portcullis'),
            'save' => __('Save changes', 'portcullis'),
            'saved' => __('Settings saved.', 'portcullis'),
            'failed' => __('The settings could not be reached. Reload the page.', 'portcullis'),
            'setUpMine' => __('Set up my second factor', 'portcullis'),
            'others' => __('Other protections', 'portcullis'),
            'who' => __('See who is missing', 'portcullis'),
            'hide' => __('Hide the list', 'portcullis'),
            'pending' => __('Accounts without a second factor', 'portcullis'),
            'account' => __('Account', 'portcullis'),
            'standing' => __('Where it stands', 'portcullis'),
            'remind' => __('Send a reminder', 'portcullis'),
            'remindHelp' => __('An email, without a link, to those not reminded in the last 24 hours.', 'portcullis'),
            'migration' => __('Coming from the Two Factor plugin', 'portcullis'),
            'takeOver' => __('Take them over', 'portcullis'),
            'why' => __('Why', 'portcullis'),
            'plugins' => __('Go to the plugins', 'portcullis'),
        ];
    }

    /**
     * Roles of the installation, by slug.
     *
     * @return array<string, string>
     */
    public function roles(): array
    {
        return array_map(translate_user_role(...), Network::roleNames());
    }

    /**
     * Whether this account already has a second factor, here or elsewhere.
     */
    public function isProtected(WP_User $user): bool
    {
        return $this->factors->hasSecondFactor($user->ID) || Account::protectedElsewhere($user);
    }

    /**
     * Whether this account has a second factor of ours, whose code can be asked for.
     */
    public function hasOwnFactor(WP_User $user): bool
    {
        return $this->factors->hasSecondFactor($user->ID);
    }

    public function usesEmail(WP_User $user): bool
    {
        return $this->factors->usesEmail($user->ID);
    }

    /**
     * The added method of this account, `null` when it has none or it is not registered.
     */
    public function addedMethod(WP_User $user): ?SecondFactorMethod
    {
        $id = $this->factors->method($user->ID);

        return $id === null ? null : $this->methods?->find($id);
    }

    /**
     * @return array<string, mixed>
     */
    public function data(WP_User $user): array
    {
        $resolved = $this->policy->resolve();
        $policy = $resolved->policy;
        $roles = $this->roles();
        $protected = $this->isProtected($user);

        return [
            'settings' => [
                'enabled' => $this->setting($policy->enabled, $resolved->enabled),
                'require_roles' => $this->setting($policy->requiredRoles, $resolved->requiredRoles),
                'grace_days' => $this->setting($policy->graceDays, $resolved->graceDays),
                'methods' => $this->setting($policy->methods(), $resolved->methods),
                'trusted_devices_days' => $this->setting($policy->trustedDays, $resolved->trustedDays),
                'passwordless' => $this->setting($resolved->passwordless, $resolved->passwordlessSource),
            ],
            'roles' => array_map(static fn (string $slug, string $name): array => ['slug' => $slug, 'name' => $name], array_keys($roles), $roles),
            'addedMethods' => $this->addedMethods(),
            'maxGraceDays' => ChangeTwoFactorPolicy::MAX_GRACE_DAYS,
            'maxTrustedDays' => TwoFactorPolicy::MAX_TRUSTED_DAYS,
            'notices' => $this->notices($resolved, $roles),
            'adoption' => $policy->enabled ? $this->adoption($this->required($policy, $roles)) : null,
            'status' => $policy->enabled
                ? ['title' => __('The second step is on', 'portcullis'), 'detail' => __('Accounts that set a second factor up are asked for its code.', 'portcullis')]
                : ['title' => __('The second step is off', 'portcullis'), 'detail' => __('A password is all it takes to sign in. Turn it on, set up your own, then choose who must have one.', 'portcullis')],
            'me' => [
                'advice' => $policy->enabled && ! $protected
                    ? __('You have no second factor yet. Set yours up first: you can only require it for your own role afterwards.', 'portcullis')
                    : null,
                'url' => SecurityScreen::url(),
                'proof' => $this->proof($user),
            ],
            'protections' => [$this->bruteForce(), $this->hiddenLogin()],
        ];
    }

    /**
     * Identifiers of the added methods registered here.
     *
     * @return list<string>
     */
    public function registeredMethods(): array
    {
        return array_map(strval(...), array_keys($this->methods?->all() ?? []));
    }

    /**
     * The accounts the screen is about: those of the required roles, or the
     * administrators while none is. Nobody while the second step is off.
     *
     * @return list<string>
     */
    public function concernedRoles(): array
    {
        $policy = $this->policy->resolve()->policy;

        if (! $policy->enabled) {
            return [];
        }

        $required = $this->required($policy, $this->roles());

        return $required === [] ? ['administrator'] : $required;
    }

    /**
     * How many of them have no second factor.
     */
    public function missing(): int
    {
        $roles = $this->concernedRoles();

        return $this->accounts->count($roles) - $this->accounts->count($roles, true);
    }

    public function explain(RefusedPolicyChangeException $refusal): string
    {
        return match ($refusal->reason) {
            PolicyRefusal::ConfirmationNeeded => __('This lowers the protection of the site: confirm it is you.', 'portcullis'),
            PolicyRefusal::ConfirmationRejected => __('That is not right. Nothing was saved.', 'portcullis'),
            PolicyRefusal::ConfirmationLockedOut => __('Too many wrong answers. Wait before trying again.', 'portcullis'),
            PolicyRefusal::Locked => __('This setting is decided by the environment or the configuration file.', 'portcullis'),
            PolicyRefusal::UnusableValue => __('One of the values cannot be used.', 'portcullis'),
            /* translators: %s: role slug. */
            PolicyRefusal::UnknownRole => sprintf(__('There is no role named %s.', 'portcullis'), $refusal->setting),
            PolicyRefusal::WouldRequireYouFirst => __('Set up your own second factor before requiring it for your role. Turn it on without your role, set yours up, then add the role.', 'portcullis'),
        };
    }

    /**
     * Why passkeys stay on, and how the accounts that need them can do without.
     */
    public function explainPasskeysStillNeeded(PasskeysStillNeededException $refusal): string
    {
        /* translators: %s: logins of accounts, separated by commas. */
        return sprintf(__('Passkeys cannot be turned off: these accounts sign in with passkeys alone: %s. Each of them can set up an authenticator app first, or an administrator can run wp portcullis 2fa reset <login>.', 'portcullis'), $this->named($refusal->accounts, $refusal->harmed));
    }

    /**
     * Logins as one list, with how many more there are. Plain text: the screen
     * shows it as text, never as markup.
     *
     * @param  list<string>  $logins  The first of them.
     * @param  int  $total  How many there are in all.
     */
    private function named(array $logins, int $total): string
    {
        $named = implode(', ', $logins);
        $more = $total - count($logins);

        /* translators: 1: logins of accounts, separated by commas, 2: how many other accounts. */
        return $more > 0 ? sprintf(_n('%1$s and %2$d more', '%1$s and %2$d more', $more, 'portcullis'), $named, $more) : $named;
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    private function addedMethods(): array
    {
        $added = [];

        foreach ($this->methods?->all() ?? [] as $method) {
            /* translators: %s: name of a second factor method */
            $added[] = ['id' => $method->id(), 'label' => sprintf(__('Also allow %s', 'portcullis'), $method->label())];
        }

        return $added;
    }

    /**
     * What is asked of this account before the protection is lowered.
     *
     * @return array{label: string, secret: bool}
     */
    private function proof(WP_User $user): array
    {
        if (! $this->hasOwnFactor($user)) {
            return ['label' => __('Your password', 'portcullis'), 'secret' => true];
        }

        $method = $this->addedMethod($user);

        return [
            'label' => match (true) {
                /* translators: %s: name of a second factor method */
                $method instanceof SecondFactorMethod => sprintf(__('%s, or a recovery code', 'portcullis'), $method->label()),
                $this->usesEmail($user) => __('Code just sent to you by email, or a recovery code', 'portcullis'),
                $this->factors->method($user->ID) !== null => __('A recovery code', 'portcullis'),
                default => __('Code of your authenticator app, or a recovery code', 'portcullis'),
            },
            'secret' => false,
        ];
    }

    /**
     * @param  array<string, string>  $roles
     * @return list<string> Required roles that exist.
     */
    private function required(TwoFactorPolicy $policy, array $roles): array
    {
        return array_values(array_intersect($policy->requiredRoles, array_keys($roles)));
    }

    /**
     * @param  bool|int|list<string>  $value
     * @return array{value: bool|int|list<string>, locked: bool, from: string}
     */
    private function setting(bool|int|array $value, SettingSource $source): array
    {
        return [
            'value' => $value,
            'locked' => $source->locks(),
            'from' => match ($source) {
                SettingSource::Environment => __('Set by an environment variable or a constant', 'portcullis'),
                /* translators: %s: file or constant name. */
                SettingSource::File => sprintf(__('Set in %s', 'portcullis'), defined(FileTwoFactorSettings::CONSTANT) ? FileTwoFactorSettings::CONSTANT : 'config/pollora/portcullis.php'),
                SettingSource::Database => __('Saved from this screen', 'portcullis'),
                SettingSource::Default => __('Default value', 'portcullis'),
            },
        ];
    }

    /**
     * @param  array<string, string>  $roles
     * @return list<string>
     */
    private function notices(ResolvedTwoFactorPolicy $resolved, array $roles): array
    {
        $notices = array_map(static fn (IgnoredSetting $ignored): string => $ignored->key === null
            ? __('Some two-factor settings are not written as a list and are ignored: see the error log.', 'portcullis')
            /* translators: %s: setting name. */
            : sprintf(__('The setting %s cannot be understood and is ignored.', 'portcullis'), $ignored->key), $resolved->ignored);

        foreach (array_diff($resolved->policy->requiredRoles, array_keys($roles)) as $unknown) {
            /* translators: %s: role slug. */
            $notices[] = sprintf(__('A second factor is required for the role %s, which does not exist.', 'portcullis'), $unknown);
        }

        foreach (array_diff($resolved->policy->addedMethods, $this->registeredMethods()) as $unknown) {
            /* translators: %s: name of a second factor method */
            $notices[] = sprintf(__('The method %s is allowed, but nothing registers it.', 'portcullis'), $unknown);
        }

        $passkeys = $resolved->policy->enabled && $resolved->policy->passkeys;
        $usable = $passkeys;

        if ($passkeys && $this->passkeys instanceof PasskeyVerifierPort && ! $this->passkeys->isAvailable()) {
            $notices[] = __('Passkeys are allowed, but cannot work until the WebAuthn library is installed: composer require web-auth/webauthn-lib.', 'portcullis');
            $usable = false;
        } elseif ($passkeys && $this->relyingParty instanceof PasskeyRelyingPartyPort && ! $this->relyingParty->relyingParty() instanceof PasskeyRelyingParty) {
            $notices[] = __('Passkeys are allowed, but browsers only offer them to a site served over HTTPS under a domain name.', 'portcullis');
            $usable = false;
        }

        foreach ((new ReviewPasswordless($this->policy, $this->passkeys, $this->relyingParty))->problems() as $problem) {
            $notices[] = PasswordlessProblemText::of($problem);
        }

        // Settings of a file or the environment never meet the refusal of the screen: their harm is told here.
        if ($resolved->policy->enabled && ! $usable) {
            $notices[] = $this->stranded();
        }

        return array_values(array_filter($notices, is_string(...)));
    }

    /**
     * Names the accounts of passkeys alone, while passkeys cannot be used.
     */
    private function stranded(): ?string
    {
        if (! $this->passkeyOnly instanceof PasskeyOnlyAccountsPort) {
            return null;
        }

        $harmed = $this->passkeyOnly->countPasskeyOnly();

        return $harmed === 0 ? null : sprintf(
            /* translators: %s: logins of accounts, separated by commas. */
            __('These accounts sign in with passkeys alone, and passkeys cannot be used here: %s. Until they can, a recovery code is the only way in for them.', 'portcullis'),
            $this->named($this->passkeyOnly->passkeyOnlyLogins(self::NAMED_ACCOUNTS), $harmed),
        );
    }

    /**
     * How many of those concerned are protected: the required roles, or the
     * administrators while none is.
     *
     * @param  list<string>  $required
     * @return array{title: string, detail: string, total: int, protected: int}|null
     */
    private function adoption(array $required): ?array
    {
        $roles = $required === [] ? ['administrator'] : $required;
        $total = $this->accounts->count($roles);

        if ($total === 0) {
            return null;
        }

        $protected = $this->accounts->count($roles, true);
        $remaining = $total - $protected;

        return [
            'title' => $required === []
                /* translators: 1: protected accounts, 2: all of them. */
                ? sprintf(__('Administrators protected: %1$d of %2$d', 'portcullis'), $protected, $total)
                /* translators: 1: protected accounts, 2: all of them. */
                : sprintf(__('Accounts protected: %1$d of %2$d', 'portcullis'), $protected, $total),
            'detail' => $remaining === 0
                ? __('Everyone concerned is protected.', 'portcullis')
                /* translators: %d: number of accounts. */
                : sprintf(_n('%d account has yet to set one up.', '%d accounts have yet to set one up.', $remaining, 'portcullis'), $remaining),
            'total' => $total,
            'protected' => $protected,
        ];
    }

    /**
     * @return array{name: string, detail: string, state: string, active: bool}
     */
    private function bruteForce(): array
    {
        $active = $this->throttle->isEnabled();
        $detail = __('Switched off with PORTCULLIS_THROTTLE_ENABLED.', 'portcullis');

        if ($active) {
            try {
                $policy = $this->throttle->settings()->policy();
            } catch (InvalidArgumentException) {
                // A rejected configuration leaves the defaults in force.
                $policy = ThrottlePolicy::defaults();
            }

            $address = $policy->forScope(SubjectScope::Ip);
            $detail = $address instanceof ScopePolicy
                /* translators: 1: number of failures, 2: duration. */
                ? sprintf(__('%1$d failures from an address lock it for %2$s.', 'portcullis'), $address->maxRetries(), human_time_diff(0, $address->lockoutDuration()))
                : __('Failed sign-ins are counted.', 'portcullis');
        }

        return [
            'name' => __('Blocking of repeated attempts', 'portcullis'),
            'detail' => $detail,
            'state' => $active ? __('Active', 'portcullis') : __('Off', 'portcullis'),
            'active' => $active,
        ];
    }

    /**
     * @return array{name: string, detail: string, state: string, active: bool}
     */
    private function hiddenLogin(): array
    {
        try {
            $active = (new ResolveLoginSlug($this->slug))->resolve() instanceof LoginSlug;
        } catch (InvalidLoginSlugException) {
            $active = false;
        }

        return [
            'name' => __('Hidden login address', 'portcullis'),
            'detail' => __('Set with PORTCULLIS_LOGIN_SLUG.', 'portcullis'),
            'state' => $active ? __('Active', 'portcullis') : __('Not set up', 'portcullis'),
            'active' => $active,
        ];
    }
}
