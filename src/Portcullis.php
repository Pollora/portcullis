<?php

declare(strict_types=1);

namespace Pollora\Portcullis;

use InvalidArgumentException;
use Pollora\Portcullis\Adapter\In\WordPress\AccountEnumerationGuard;
use Pollora\Portcullis\Adapter\In\WordPress\AccountIdentifier;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\IdentityProof;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\ImportRoutes;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\ImportView;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\PendingView;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsPage;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsRoutes;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsView;
use Pollora\Portcullis\Adapter\In\WordPress\AttemptPurgeScheduler;
use Pollora\Portcullis\Adapter\In\WordPress\AuthorArchiveGuard;
use Pollora\Portcullis\Adapter\In\WordPress\AuthorLinkRewriter;
use Pollora\Portcullis\Adapter\In\WordPress\Cli\PasswordlessCommand;
use Pollora\Portcullis\Adapter\In\WordPress\Cli\PortcullisCommand;
use Pollora\Portcullis\Adapter\In\WordPress\Cli\TwoFactorCommand;
use Pollora\Portcullis\Adapter\In\WordPress\EnrolmentForms;
use Pollora\Portcullis\Adapter\In\WordPress\GenericLoginErrors;
use Pollora\Portcullis\Adapter\In\WordPress\GenericLostPasswordAnswer;
use Pollora\Portcullis\Adapter\In\WordPress\HiddenLoginRouter;
use Pollora\Portcullis\Adapter\In\WordPress\LoginPage;
use Pollora\Portcullis\Adapter\In\WordPress\LoginThrottleGuard;
use Pollora\Portcullis\Adapter\In\WordPress\LoginUrlRewriter;
use Pollora\Portcullis\Adapter\In\WordPress\OpenSessionGuard;
use Pollora\Portcullis\Adapter\In\WordPress\PasskeyLoginButton;
use Pollora\Portcullis\Adapter\In\WordPress\PasswordlessHealth;
use Pollora\Portcullis\Adapter\In\WordPress\PasswordlessLogin;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorForm;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorLoginGate;
use Pollora\Portcullis\Adapter\In\WordPress\SecondFactorScreen;
use Pollora\Portcullis\Adapter\In\WordPress\SecurityScreen;
use Pollora\Portcullis\Adapter\In\WordPress\SessionGrant;
use Pollora\Portcullis\Adapter\In\WordPress\SlugCollisionNotice;
use Pollora\Portcullis\Adapter\In\WordPress\StockAliasRouter;
use Pollora\Portcullis\Adapter\In\WordPress\StorageHealthNotice;
use Pollora\Portcullis\Adapter\In\WordPress\TranslationLoader;
use Pollora\Portcullis\Adapter\Out\Pollora\PolloraHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WebAuthn\LibraryPasskeyVerifier;
use Pollora\Portcullis\Adapter\Out\WordPress\CookieLoginStep;
use Pollora\Portcullis\Adapter\Out\WordPress\CookiePasskeyLoginToken;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentAccountEnumerationSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentFeatureToggle;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentReader;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentSlugProvider;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentThrottleSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\ErrorLogLockoutNotifier;
use Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\KeyedCodeHasher;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\StoredTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\SuperglobalClientAddress;
use Pollora\Portcullis\Adapter\Out\WordPress\SuperglobalRequestContext;
use Pollora\Portcullis\Adapter\Out\WordPress\SystemClock;
use Pollora\Portcullis\Adapter\Out\WordPress\ThemeNotFoundResponder;
use Pollora\Portcullis\Adapter\Out\WordPress\TransientAnonymousChallengeStore;
use Pollora\Portcullis\Adapter\Out\WordPress\TransientPendingLoginStore;
use Pollora\Portcullis\Adapter\Out\WordPress\TwoFactorPluginFactors;
use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressAccountDirectory;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressPasskeyRelyingParty;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressSecondFactorEvents;
use Pollora\Portcullis\Adapter\Out\WordPress\WpdbAttemptStore;
use Pollora\Portcullis\Adapter\Out\WordPress\WpdbSchema;
use Pollora\Portcullis\Adapter\Out\WordPress\WpLoginScreenRenderer;
use Pollora\Portcullis\Application\Service\AccountFactors;
use Pollora\Portcullis\Application\Service\ActivateTotp;
use Pollora\Portcullis\Application\Service\AnonymousPasskeyChallenges;
use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\CheckLockout;
use Pollora\Portcullis\Application\Service\ClassifyStockAlias;
use Pollora\Portcullis\Application\Service\ClearAttempts;
use Pollora\Portcullis\Application\Service\ConcealAuthorArchive;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\EnrolAuthenticator;
use Pollora\Portcullis\Application\Service\EnrolEmail;
use Pollora\Portcullis\Application\Service\EnrolFirstPasskey;
use Pollora\Portcullis\Application\Service\EnrolMethod;
use Pollora\Portcullis\Application\Service\EnrolPasskey;
use Pollora\Portcullis\Application\Service\FollowUpEnrolments;
use Pollora\Portcullis\Application\Service\GenerateRecoveryCodes;
use Pollora\Portcullis\Application\Service\GuardDefaultEndpoints;
use Pollora\Portcullis\Application\Service\ImportLegacyFactors;
use Pollora\Portcullis\Application\Service\KeepPasskeysOnly;
use Pollora\Portcullis\Application\Service\LimitPasskeyChallenges;
use Pollora\Portcullis\Application\Service\MatchHiddenLoginRequest;
use Pollora\Portcullis\Application\Service\PasskeyChallenges;
use Pollora\Portcullis\Application\Service\PasswordlessFromPolicy;
use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Application\Service\RecordFailedAttempt;
use Pollora\Portcullis\Application\Service\RemoveAccountRoutes;
use Pollora\Portcullis\Application\Service\RemoveCommentAuthorClass;
use Pollora\Portcullis\Application\Service\RemoveOembedAuthor;
use Pollora\Portcullis\Application\Service\RemoveSecondFactor;
use Pollora\Portcullis\Application\Service\RenewRecoveryCodes;
use Pollora\Portcullis\Application\Service\ResolveClientIp;
use Pollora\Portcullis\Application\Service\ResolveLoginSlug;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Application\Service\RewriteLoginUrl;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\SignInWithoutPassword;
use Pollora\Portcullis\Application\Service\SignInWithPasskey;
use Pollora\Portcullis\Application\Service\TrustedBrowsers;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\InvalidLoginSlugException;
use Pollora\Portcullis\Domain\Model\AuthorArchivePolicy;
use Pollora\Portcullis\Domain\Model\LoginSlug;
use Pollora\Portcullis\Domain\Model\ThrottlePolicy;
use Pollora\Portcullis\Domain\Model\ThrottleSettings;
use Pollora\Portcullis\Port\Out\AccountEnumerationSettingsPort;
use Pollora\Portcullis\Port\Out\AttemptStorePort;
use Pollora\Portcullis\Port\Out\FeatureTogglePort;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\SlugProviderPort;
use Pollora\Portcullis\Port\Out\ThrottleSettingsPort;
use Throwable;

/**
 * Composition root: wires the adapters to the use cases and registers the hooks.
 *
 * Nothing has to call this. Requiring the package is enough — {@see Bootstrap}
 * is registered through Composer's `autoload.files` and schedules the boot on
 * its own. The method stays public for hosts that want to control the moment, or
 * to inject their own adapters:
 *
 * ```php
 * \Pollora\Portcullis\Portcullis::boot(store: new MyRedisAttemptStore());
 * ```
 *
 * The package is made of three features, booted independently so that any of
 * them can be used without the others:
 *
 * - **Hidden login** serves the login screen from `PORTCULLIS_LOGIN_SLUG`, and
 *   answers `wp-login.php` and anonymous `wp-admin/` requests with a 404. No slug
 *   configured leaves it dormant. That is a deliberate fail-open — a freshly
 *   provisioned environment, a restored dump or a missing `.env` entry must leave
 *   a site usable rather than lock everybody out of an installation nobody can
 *   reach a terminal on.
 * - **Brute-force protection** locks out addresses and accounts after repeated
 *   failed logins. Enabled by default, switched off with
 *   `PORTCULLIS_THROTTLE_ENABLED=false`.
 * - **Account enumeration protection** stops WordPress from publishing account
 *   slugs — the logins, unless changed by hand. Enabled by default, switched off
 *   with `PORTCULLIS_HIDE_ACCOUNTS=false`. `PORTCULLIS_AUTHOR_ARCHIVES=false`
 *   closes the author archives, on its own.
 *
 * `PORTCULLIS_ENABLED` set to a falsy value switches them all off. Enabled by
 * default: an installation that pulled the package in has opted in.
 */
final class Portcullis
{
    /**
     * Package version, exposed for host applications that report their stack.
     */
    public const string VERSION = '2.0.1';

    /**
     * Guards against registering the hooks twice.
     *
     * The package can be reached both by the Composer bootstrap and by an
     * explicit call from a host, and duplicate filters would rewrite login URLs
     * twice over.
     */
    private static bool $booted = false;

    /**
     * Boots the package.
     *
     * @param  SlugProviderPort|null  $slugProvider  Where to read the slug from. Defaults to
     *                                               {@see EnvironmentSlugProvider}, which reads the
     *                                               `PORTCULLIS_LOGIN_SLUG` constant then the environment.
     * @param  FeatureTogglePort|null  $toggle  Where to read the kill switch from. Defaults to
     *                                          {@see EnvironmentFeatureToggle}.
     * @param  HookRegistrarPort|null  $hooks  Hook system to register against. Defaults to
     *                                         Pollora's `Action`/`Filter` layer when it is usable,
     *                                         and to the plain WordPress plugin API otherwise.
     * @param  ThrottleSettingsPort|null  $throttleSettings  Where to read the brute-force protection
     *                                                       settings from. Defaults to
     *                                                       {@see EnvironmentThrottleSettings}.
     * @param  AttemptStorePort|null  $store  Where failure counters are kept. Defaults to
     *                                        {@see WpdbAttemptStore}, a dedicated table.
     * @param  AccountEnumerationSettingsPort|null  $enumerationSettings  Where to read the account
     *                                                                    enumeration settings from.
     *                                                                    Defaults to
     *                                                                    {@see EnvironmentAccountEnumerationSettings}.
     */
    public static function boot(
        ?SlugProviderPort $slugProvider = null,
        ?FeatureTogglePort $toggle = null,
        ?HookRegistrarPort $hooks = null,
        ?ThrottleSettingsPort $throttleSettings = null,
        ?AttemptStorePort $store = null,
        ?AccountEnumerationSettingsPort $enumerationSettings = null,
    ): void {
        if (self::$booted) {
            return;
        }

        if (! ($toggle ?? new EnvironmentFeatureToggle)->state()->isEnabled()) {
            return;
        }

        self::$booted = true;

        $provider = $slugProvider ?? new EnvironmentSlugProvider;
        $registrar = $hooks ?? self::detectHookRegistrar();

        $enumerationSettings ??= new EnvironmentAccountEnumerationSettings;

        (new TranslationLoader($registrar))->register();

        self::bootHiddenLogin($provider, $registrar);
        self::bootAccountEnumeration($enumerationSettings, $registrar);
        self::bootAuthorArchives($enumerationSettings, $registrar);

        $throttleSettings ??= new EnvironmentThrottleSettings;

        $command = self::bootThrottle($throttleSettings, $store, $provider, $enumerationSettings, $registrar)
            ?? new PortcullisCommand($provider, enumerationSettings: $enumerationSettings);

        PortcullisCommand::register($command);
        $policy = self::twoFactorPolicy($registrar);
        TwoFactor::answerFrom($policy);

        self::bootTwoFactorLogin($policy, $store, $registrar, $throttleSettings);
        self::bootSettingsScreen($policy, $throttleSettings, $provider, $store, $registrar);
        self::bootTwoFactorCommand($store, $registrar);
    }

    /**
     * Wires Settings > Secure login, whether or not the second factor is on:
     * that screen is one of the places to turn it on.
     */
    private static function bootSettingsScreen(
        ResolveTwoFactorPolicy $policy,
        ThrottleSettingsPort $throttleSettings,
        SlugProviderPort $provider,
        ?AttemptStorePort $store,
        HookRegistrarPort $registrar,
    ): void {
        $factors = new UserMetaSecondFactorStore;
        $directory = new WordPressAccountDirectory;
        $view = new SettingsView($policy, $directory, $factors, $throttleSettings, $provider, new FilteredSecondFactorMethods($registrar), new LibraryPasskeyVerifier, new WordPressPasskeyRelyingParty, $directory);
        $store ??= self::defaultAttemptStore();
        $clock = new SystemClock;
        $events = new WordPressSecondFactorEvents($registrar);
        $hasher = new WordPressRecoveryCodeHasher;
        $emails = new EmailCodes($factors, new KeyedCodeHasher(self::secondFactorSecret()), $events, $clock);
        $verify = $store instanceof AttemptStorePort
            ? new VerifySecondFactor($factors, SodiumSecretCipher::fromEnvironment(), $hasher, $store, self::secondFactorSubjects(), $clock, $events, $emails, new FilteredSecondFactorMethods($registrar))
            : null;
        $follow = new FollowUpEnrolments($directory, $factors, new SecondFactorRequirement($policy, $factors, $clock), $events, $clock);

        $change = new ChangeTwoFactorPolicy($policy, new StoredTwoFactorSettings, $directory);
        $review = new ReviewPasswordless($policy, new LibraryPasskeyVerifier, new WordPressPasskeyRelyingParty);
        (new PasswordlessHealth(new PasswordlessFromPolicy($policy), $review, $throttleSettings, $registrar))->register();
        PasswordlessCommand::register(new PasswordlessCommand($policy, $change, $review));
        (new SettingsRoutes($view, $change, $registrar, new PendingView($follow, $clock), $verify, $emails))->register();
        (new ImportRoutes(new ImportView(new ImportLegacyFactors(new TwoFactorPluginFactors, $factors, SodiumSecretCipher::fromEnvironment(), $clock), $policy), $registrar, new IdentityProof($view, $verify, $emails)))->register();
        (new SettingsPage($registrar, static function (): never {
            exit;
        }))->register();
    }

    /**
     * The trusted proxies and the allowlist of the throttle settings, or none
     * when they cannot be read: {@see self::bootThrottle()} reports why.
     */
    private static function addressRules(ThrottleSettingsPort $settingsPort): ThrottleSettings
    {
        try {
            return $settingsPort->settings();
        } catch (InvalidArgumentException) {
            return new ThrottleSettings(ThrottlePolicy::defaults(), [], [], EnvironmentThrottleSettings::derivedSecret(), true);
        }
    }

    /**
     * The second factor policy: constants and environment first, then the
     * configuration file, then what was saved in the database. Settings that
     * cannot be used are reported.
     */
    private static function twoFactorPolicy(HookRegistrarPort $registrar): ResolveTwoFactorPolicy
    {
        $policy = new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings, new FileTwoFactorSettings, new StoredTwoFactorSettings]);

        foreach ($policy->resolve()->ignored as $ignored) {
            self::reportMisconfiguration(new InvalidArgumentException($ignored->message()), $registrar);
        }

        return $policy;
    }

    /**
     * Wires the second step of the sign-on, when two-factor authentication is on.
     *
     * Booted after the brute-force protection, whose verdict on `authenticate`
     * must be known first, and independent of it.
     *
     * @param  ResolveTwoFactorPolicy  $policy  Source of the policy.
     * @param  AttemptStorePort|null  $store  Injected store, `null` for the default table.
     * @param  HookRegistrarPort  $registrar  Hook system of the host.
     * @param  ThrottleSettingsPort  $throttleSettings  Where the trusted proxies and the allowlist come from.
     */
    private static function bootTwoFactorLogin(ResolveTwoFactorPolicy $policy, ?AttemptStorePort $store, HookRegistrarPort $registrar, ThrottleSettingsPort $throttleSettings): void
    {
        if (! $policy->policy()->enabled) {
            return;
        }

        $store ??= self::defaultAttemptStore();

        if (! $store instanceof AttemptStorePort) {
            return;
        }

        $clock = new SystemClock;

        // Codes and passkey challenges are counted in the same table as failed
        // passwords, which only the brute-force protection purges.
        if (! $throttleSettings->isEnabled()) {
            (new AttemptPurgeScheduler($store, $clock, $registrar))->register();
        }

        $factors = new UserMetaSecondFactorStore;
        $cipher = SodiumSecretCipher::fromEnvironment();
        $hasher = new WordPressRecoveryCodeHasher;
        $codes = new GenerateRecoveryCodes($factors, $hasher);
        $pending = new PendingLogins(new TransientPendingLoginStore, $clock);
        $requirement = new SecondFactorRequirement($policy, $factors, $clock);
        $events = new WordPressSecondFactorEvents($registrar);
        $emails = new EmailCodes($factors, new KeyedCodeHasher(self::secondFactorSecret()), $events, $clock);
        $verify = new VerifySecondFactor($factors, $cipher, $hasher, $store, self::secondFactorSubjects(), $clock, $events, $emails, new FilteredSecondFactorMethods($registrar));
        $enrol = new EnrolAuthenticator($factors, $cipher, new ActivateTotp($factors, $cipher, $clock), $codes, $events);
        $step = new CookieLoginStep;
        $page = new LoginPage($step);
        $forms = new EnrolmentForms;
        $session = new SessionGrant($pending, $step, $page, $registrar);
        $enrolMethod = new EnrolMethod($factors, new FilteredSecondFactorMethods($registrar), $codes, $events, $policy);
        $enrolEmail = new EnrolEmail($factors, $emails, $codes, $events);
        $browsers = new TrustedBrowsers($factors, $policy, $clock, new PasswordlessFromPolicy($policy), $factors);

        $gate = new SecondFactorLoginGate($requirement, $pending, $step, $clock, $registrar, $browsers);
        $gate->register();
        (new OpenSessionGuard($requirement, $registrar))->register();
        // Cheap to build: the library behind the verifier loads on first use only.
        $passkeyVerifier = new LibraryPasskeyVerifier;
        $challenges = new PasskeyChallenges($factors, $clock);
        $relyingParty = new WordPressPasskeyRelyingParty;
        $signInWithPasskey = new SignInWithPasskey($factors, $passkeyVerifier, $challenges, $clock);
        $signInAlone = new SignInWithoutPassword($factors, $factors, $passkeyVerifier, new AnonymousPasskeyChallenges(new TransientAnonymousChallengeStore, $clock), $clock);
        $passwordless = new PasswordlessLogin(
            $signInAlone,
            $verify,
            $relyingParty,
            $requirement,
            new CookiePasskeyLoginToken,
            new PasswordlessFromPolicy($policy),
            $registrar,
            $gate->notePasskey(...),
        );
        $passwordless->register();
        (new PasskeyLoginButton(
            $passwordless,
            $signInAlone,
            new LimitPasskeyChallenges($store, self::secondFactorSubjects(), new ResolveClientIp, new SuperglobalClientAddress, $clock, self::addressRules($throttleSettings)),
            new CookiePasskeyLoginToken,
            $step,
            $clock,
            $registrar,
        ))->register();
        $standing = new AccountFactors($factors, $factors);
        $passkeys = new EnrolPasskey($factors, $passkeyVerifier, $challenges, $clock, $browsers, $events);
        $firstPasskey = new EnrolFirstPasskey($passkeys, $codes, $factors);
        (new SecondFactorScreen($pending, $requirement, $verify, $enrol, $step, new SecondFactorForm, $forms, $session, $page, $registrar, $factors, $emails, $enrolEmail, $browsers, new FilteredSecondFactorMethods($registrar), $enrolMethod, $signInWithPasskey, $relyingParty, $standing, $firstPasskey))->register();

        (new SecurityScreen($requirement, $factors, $verify, $enrol, new RenewRecoveryCodes($codes, $events), new RemoveSecondFactor($factors, $events, new FilteredSecondFactorMethods($registrar)), $forms, $page, $step, $registrar, $emails, $enrolEmail, $browsers, new FilteredSecondFactorMethods($registrar), $enrolMethod, $passkeys, $relyingParty, $signInWithPasskey, $standing, new KeepPasskeysOnly($factors, $standing, $factors, $events, new FilteredSecondFactorMethods($registrar), new RenewRecoveryCodes($codes, $events)), $firstPasskey, new ReviewPasswordless($policy, $passkeyVerifier, $relyingParty)))->register();
    }

    /**
     * Wires the hidden login screen, when a valid slug is configured.
     *
     * @param  SlugProviderPort  $provider  Source of the raw slug.
     * @param  HookRegistrarPort  $registrar  Hook system of the host.
     */
    private static function bootHiddenLogin(SlugProviderPort $provider, HookRegistrarPort $registrar): void
    {
        try {
            $slug = (new ResolveLoginSlug($provider))->resolve();
        } catch (InvalidLoginSlugException $invalidLoginSlugException) {
            self::reportMisconfiguration($invalidLoginSlugException, $registrar);

            return;
        }

        if (! $slug instanceof LoginSlug) {
            return;
        }

        $context = new SuperglobalRequestContext($registrar);

        (new LoginUrlRewriter($slug, new RewriteLoginUrl, $registrar))->register();

        (new HiddenLoginRouter(
            $slug,
            $context,
            new MatchHiddenLoginRequest,
            new GuardDefaultEndpoints,
            new WpLoginScreenRenderer($context),
            new ThemeNotFoundResponder($context, $registrar),
            $registrar,
        ))->register();

        (new StockAliasRouter(new ClassifyStockAlias, $context, $registrar))->register();

        (new SlugCollisionNotice($slug, $registrar))->register();
    }

    /**
     * Wires the account enumeration protection, when it is enabled, and tells
     * {@see AccountEnumeration} whether it is.
     *
     * @param  AccountEnumerationSettingsPort  $settings  Source of the settings.
     * @param  HookRegistrarPort  $registrar  Hook system of the host.
     */
    private static function bootAccountEnumeration(AccountEnumerationSettingsPort $settings, HookRegistrarPort $registrar): void
    {
        AccountEnumeration::answer($settings->isEnabled());

        if (! $settings->isEnabled()) {
            return;
        }

        (new AccountEnumerationGuard(
            new RemoveAccountRoutes,
            new RemoveCommentAuthorClass,
            new RemoveOembedAuthor,
            $registrar,
        ))->register();
    }

    /**
     * Wires the author archive policy, independent of the account enumeration
     * protection: a headless front end may need the REST routes and still close
     * the archives.
     *
     * @param  AccountEnumerationSettingsPort  $settings  Source of the settings.
     * @param  HookRegistrarPort  $registrar  Hook system of the host.
     */
    private static function bootAuthorArchives(AccountEnumerationSettingsPort $settings, HookRegistrarPort $registrar): void
    {
        $policy = $settings->authorArchivePolicy();

        if ($policy === AuthorArchivePolicy::Untouched) {
            return;
        }

        (new AuthorArchiveGuard(new ConcealAuthorArchive($policy), $registrar))->register();

        if ($policy === AuthorArchivePolicy::Closed) {
            (new AuthorLinkRewriter($registrar))->register();
        }
    }

    /**
     * Wires the brute-force protection, when it is enabled.
     *
     * A rejected configuration does not switch the protection off: the defaults
     * apply, and the error is reported. Letting a typo in a threshold disable a
     * security control silently would be the worst of both worlds.
     *
     * @param  ThrottleSettingsPort  $settingsPort  Source of the settings.
     * @param  AttemptStorePort|null  $store  Injected store, `null` for the default table.
     * @param  SlugProviderPort  $provider  Source of the raw slug, for the CLI command.
     * @param  AccountEnumerationSettingsPort  $enumerationSettings  Account enumeration settings, for the CLI command.
     * @param  HookRegistrarPort  $registrar  Hook system of the host.
     * @return PortcullisCommand|null The CLI command wired with the protection, `null` when it is off.
     */
    private static function bootThrottle(
        ThrottleSettingsPort $settingsPort,
        ?AttemptStorePort $store,
        SlugProviderPort $provider,
        AccountEnumerationSettingsPort $enumerationSettings,
        HookRegistrarPort $registrar,
    ): ?PortcullisCommand {
        if (! $settingsPort->isEnabled()) {
            return null;
        }

        try {
            $settings = $settingsPort->settings();
            $subjects = new DeriveSubjects($settings->secret());
        } catch (InvalidArgumentException $invalidArgumentException) {
            self::reportMisconfiguration($invalidArgumentException, $registrar);

            $settings = new ThrottleSettings(ThrottlePolicy::defaults(), [], [], EnvironmentThrottleSettings::derivedSecret(), true);
            $subjects = new DeriveSubjects($settings->secret());
        }

        $schema = null;

        if (! $store instanceof AttemptStorePort) {
            $wpdb = $GLOBALS['wpdb'] ?? null;

            if (! $wpdb instanceof \wpdb) {
                return null;
            }

            $schema = new WpdbSchema($wpdb);
            $store = new WpdbAttemptStore($wpdb, $schema);
        }

        $clock = new SystemClock;
        $accounts = new AccountIdentifier;
        $purge = new AttemptPurgeScheduler($store, $clock, $registrar);

        (new LoginThrottleGuard(
            $settings,
            new CheckLockout($store, $clock),
            new RecordFailedAttempt($store, $settings->policy(), $clock),
            new ClearAttempts($store),
            $subjects,
            new ResolveClientIp,
            new SuperglobalClientAddress,
            $accounts,
            new ErrorLogLockoutNotifier($registrar),
            $clock,
            $registrar,
        ))->register();

        $purge->register();

        if ($schema instanceof WpdbSchema) {
            (new StorageHealthNotice($schema, $registrar))->register();
        }

        if ($settings->genericErrors()) {
            (new GenericLoginErrors($registrar))->register();
            (new GenericLostPasswordAnswer(new CookieLoginStep, $registrar))->register();
        }

        return new PortcullisCommand($provider, $settings, $store, $subjects, $accounts, $clock, $purge, $schema, $enumerationSettings);
    }

    /**
     * Wires `wp portcullis 2fa`, whether or not the brute-force protection is on.
     *
     * @param  AttemptStorePort|null  $store  Injected store, `null` for the default table.
     */
    private static function bootTwoFactorCommand(?AttemptStorePort $store, HookRegistrarPort $registrar): void
    {
        if (! defined('WP_CLI') || ! WP_CLI) {
            return;
        }

        $store ??= self::defaultAttemptStore();

        if (! $store instanceof AttemptStorePort) {
            return;
        }

        $factors = new UserMetaSecondFactorStore;
        $cipher = SodiumSecretCipher::fromEnvironment();

        TwoFactorCommand::register(new TwoFactorCommand(
            $factors,
            $cipher,
            $store,
            self::secondFactorSubjects(),
            new WordPressSecondFactorEvents($registrar),
            new FilteredSecondFactorMethods($registrar),
            new ImportLegacyFactors(new TwoFactorPluginFactors, $factors, $cipher, new SystemClock),
            $factors,
        ));
    }

    /**
     * The dedicated table, `null` outside a WordPress with a database.
     */
    private static function defaultAttemptStore(): ?AttemptStorePort
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        return $wpdb instanceof \wpdb ? new WpdbAttemptStore($wpdb, new WpdbSchema($wpdb)) : null;
    }

    /**
     * Storage keys of the second factor counters, the same as the brute-force
     * protection uses when it is on.
     */
    private static function secondFactorSubjects(): DeriveSubjects
    {
        return new DeriveSubjects(self::secondFactorSecret());
    }

    /**
     * `PORTCULLIS_SECRET` when it is long enough, else one derived from the keys of WordPress.
     */
    private static function secondFactorSecret(): string
    {
        $secret = (new EnvironmentReader)->string(EnvironmentThrottleSettings::SECRET);

        return $secret !== null && strlen($secret) >= DeriveSubjects::MINIMUM_SECRET_LENGTH
            ? $secret
            : EnvironmentThrottleSettings::derivedSecret();
    }

    /**
     * Picks the hook implementation that fits the host.
     *
     * On Pollora, hooks registered through the framework take part in its own
     * lifecycle; on anything else, the WordPress plugin API is the only option.
     */
    private static function detectHookRegistrar(): HookRegistrarPort
    {
        return PolloraHookRegistrar::isAvailable()
            ? new PolloraHookRegistrar
            : new WordPressHookRegistrar;
    }

    /**
     * Surfaces a configuration error without breaking the site.
     *
     * A rejected setting leaves the feature in a safe state — WordPress' stock
     * login for a bad slug, the default thresholds for bad thresholds — which is
     * also a silent one: hence both a log line for the operator and an admin
     * notice for whoever ends up wondering why the configuration is ignored.
     *
     * @param  Throwable  $exception  The validation failure.
     * @param  HookRegistrarPort  $hooks  Hook system of the host.
     */
    private static function reportMisconfiguration(Throwable $exception, HookRegistrarPort $hooks): void
    {
        error_log('[portcullis] '.$exception->getMessage());

        $hooks->addAction('admin_notices', static function () use ($exception): void {
            if (! current_user_can('manage_options')) {
                return;
            }

            printf(
                '<div class="notice notice-error"><p><strong>Portcullis</strong> — %s</p></div>',
                esc_html($exception->getMessage())
            );
        }, 10, 0);
    }
}
