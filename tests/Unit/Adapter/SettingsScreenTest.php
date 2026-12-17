<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\Admin\PendingView;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsAccess;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsPage;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsRoutes;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsView;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\FilteredSecondFactorMethods;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\StoredTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressAccountDirectory;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressSecondFactorEvents;
use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\FollowUpEnrolments;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\SecondFactorRequirement;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\InvalidThrottlePolicyException;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\ThrottlePolicy;
use Pollora\Portcullis\Domain\Model\ThrottleSettings;
use Pollora\Portcullis\Domain\Model\Totp;
use Pollora\Portcullis\Domain\Model\TotpSecret;
use Pollora\Portcullis\Port\Out\ThrottleSettingsPort;
use Pollora\Portcullis\Tests\Support\Admin;
use Pollora\Portcullis\Tests\Support\FakeSecondFactorMethod;
use Pollora\Portcullis\Tests\Support\FixedPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemorySlugProvider;
use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\RecordingMailbox;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\ResponseSent;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;
use Pollora\Portcullis\Tests\Support\Wp;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

function throttleShown(bool $enabled = true, bool $broken = false): ThrottleSettingsPort
{
    return new class($enabled, $broken) implements ThrottleSettingsPort
    {
        public function __construct(private readonly bool $enabled, private readonly bool $broken) {}

        public function isEnabled(): bool
        {
            return $this->enabled;
        }

        public function settings(): ThrottleSettings
        {
            if ($this->broken) {
                throw InvalidThrottlePolicyException::notAnInteger('X', 'y');
            }

            return new ThrottleSettings(ThrottlePolicy::defaults(), [], [], str_repeat('s', 32), true);
        }
    };
}

/**
 * @param  array<string, mixed>  $file
 */
function resolver(array $file = []): ResolveTwoFactorPolicy
{
    return new ResolveTwoFactorPolicy([new EnvironmentTwoFactorSettings, new FileTwoFactorSettings(fn (): array => ['two_factor' => $file]), new StoredTwoFactorSettings]);
}

/**
 * @param  array<string, mixed>  $file
 */
function settingsView(array $file = [], ?ThrottleSettingsPort $throttle = null, ?string $slug = null): SettingsView
{
    return new SettingsView(resolver($file), new WordPressAccountDirectory, new UserMetaSecondFactorStore, $throttle ?? throttleShown(), new InMemorySlugProvider($slug), new FilteredSecondFactorMethods(new WordPressHookRegistrar));
}

function account(int $id, string $role = 'administrator', bool $protected = false): WP_User
{
    $user = new WP_User($id, 'user'.$id);
    $user->roles = [$role];
    Wp::$usersById[$id] = $user;

    if ($protected) {
        update_user_meta($id, UserMetaSecondFactorStore::SECRET, 'sealed');
    }

    return $user;
}

it('shows the value and the origin of each setting, locked when the deployment decides', function (): void {
    update_option('portcullis_two_factor', ['grace_days' => 3]);

    $data = settingsView(['enabled' => true])->data(account(1));

    expect($data['settings'])->toBe([
        'enabled' => ['value' => true, 'locked' => true, 'from' => 'Set in config/pollora/portcullis.php'],
        'require_roles' => ['value' => [], 'locked' => false, 'from' => 'Default value'],
        'grace_days' => ['value' => 3, 'locked' => false, 'from' => 'Saved from this screen'],
        'methods' => ['value' => ['totp', 'recovery_codes', 'passkey'], 'locked' => false, 'from' => 'Default value'],
        'trusted_devices_days' => ['value' => 0, 'locked' => false, 'from' => 'Default value'],
        'passwordless' => ['value' => false, 'locked' => false, 'from' => 'Default value'],
    ])
        ->and($data['roles'])->toBe([['slug' => 'administrator', 'name' => 'Administrator'], ['slug' => 'editor', 'name' => 'Editor']])
        ->and($data['maxGraceDays'])->toBe(365)
        ->and($data['maxTrustedDays'])->toBe(90)
        ->and($data['notices'])->toBe([]);
});

it('says when the environment decides', function (): void {
    $_ENV['PORTCULLIS_2FA'] = 'true';

    $data = settingsView()->data(account(1));
    unset($_ENV['PORTCULLIS_2FA']);

    expect($data['settings']['enabled'])->toBe(['value' => true, 'locked' => true, 'from' => 'Set by an environment variable or a constant']);
});

it('warns about settings it ignores and roles that do not exist', function (): void {
    update_option('portcullis_two_factor', 'broken');

    expect(settingsView(['grace_days' => 'soon', 'require_roles' => ['ghost']])->data(account(1))['notices'])->toBe([
        'The setting grace_days cannot be understood and is ignored.',
        'Some two-factor settings are not written as a list and are ignored: see the error log.',
        'A second factor is required for the role ghost, which does not exist.',
    ]);
});

it('counts who is protected among the roles concerned', function (array $required, string $title, string $detail): void {
    account(1, 'administrator', true);
    account(2, 'editor');
    account(3, 'editor');

    $adoption = settingsView(['enabled' => true, 'require_roles' => $required])->data(account(4, 'subscriber'))['adoption'];

    expect($adoption['title'])->toBe($title)->and($adoption['detail'])->toBe($detail);
})->with([
    'nobody required yet' => [[], 'Administrators protected: 1 of 1', 'Everyone concerned is protected.'],
    'editors' => [['editor'], 'Accounts protected: 0 of 2', '2 accounts have yet to set one up.'],
    'both' => [['administrator', 'editor', 'ghost'], 'Accounts protected: 1 of 3', '2 accounts have yet to set one up.'],
]);

it('counts nothing while off, or with nobody concerned', function (): void {
    account(1, 'editor');

    expect(settingsView(['enabled' => false])->data(account(2, 'editor'))['adoption'])->toBeNull()
        ->and(settingsView(['enabled' => true])->data(account(2, 'editor'))['adoption'])->toBeNull();
});

it('tells who has no second factor to set it up first', function (bool $enabled, bool $protected, bool $advised): void {
    $me = settingsView(['enabled' => $enabled])->data(account(1, 'administrator', $protected))['me'];

    expect($me['advice'] !== null)->toBe($advised)->and($me['url'])->toContain('action=portcullis_security');
})->with([[true, false, true], [true, true, false], [false, false, false]]);

it('reports the other protections', function (bool $throttled, bool $broken, ?string $slug, array $expected): void {
    $protections = settingsView(throttle: throttleShown($throttled, $broken), slug: $slug)->data(account(1))['protections'];
    assert(is_array($protections));

    expect(array_map(static fn (mixed $p): array => is_array($p) ? [$p['active'], $p['state'], $p['detail']] : [], $protections))->toBe($expected);
})->with([
    'both' => [true, false, 'porte', [[true, 'Active', '4 failures from an address lock it for 20 mins.'], [true, 'Active', 'Set with PORTCULLIS_LOGIN_SLUG.']]],
    'neither' => [false, false, null, [[false, 'Off', 'Switched off with PORTCULLIS_THROTTLE_ENABLED.'], [false, 'Not set up', 'Set with PORTCULLIS_LOGIN_SLUG.']]],
    'rejected configuration' => [true, true, 'wp-admin', [[true, 'Active', '4 failures from an address lock it for 20 mins.'], [false, 'Not set up', 'Set with PORTCULLIS_LOGIN_SLUG.']]],
]);

const CONFIRM_SECRET = 'a-secret-long-enough-to-seal-the-keys-with';

function confirming(): VerifySecondFactor
{
    return new VerifySecondFactor(
        new UserMetaSecondFactorStore,
        new SodiumSecretCipher(CONFIRM_SECRET),
        new WordPressRecoveryCodeHasher,
        new InMemoryAttemptStore,
        new DeriveSubjects(str_repeat('s', 32)),
        new FrozenClock(1_000_000),
        new RecordingSecondFactorEvents,
        new EmailCodes(new UserMetaSecondFactorStore, new WordPressRecoveryCodeHasher, new RecordingMailbox, new FrozenClock(1_000_000)),
        new FilteredSecondFactorMethods(new WordPressHookRegistrar),
    );
}

/**
 * @param  array<string, mixed>  $file
 */
function settingsRoutes(array $file = [], bool $verify = true): SettingsRoutes
{
    return new SettingsRoutes(settingsView($file), new ChangeTwoFactorPolicy(resolver($file), new StoredTwoFactorSettings), new WordPressHookRegistrar, pendingView($file), $verify ? confirming() : null);
}

/**
 * @param  array<string, mixed>  $file
 */
function pendingView(array $file = [], int $now = 1_000_000): PendingView
{
    $factors = new UserMetaSecondFactorStore;
    $clock = new FrozenClock($now);

    return new PendingView(
        new FollowUpEnrolments(new WordPressAccountDirectory, $factors, new SecondFactorRequirement(resolver($file), $factors, $clock), new WordPressSecondFactorEvents(new WordPressHookRegistrar), $clock),
        $clock,
    );
}

it('declares its routes behind the permission check, out of the index', function (string $route): void {
    settingsRoutes()->register();
    do_action('rest_api_init');

    $routes = Admin::$routes[$route];

    expect(array_column($routes, 'methods'))->toBe(['GET', 'POST'])
        ->and(array_column($routes, 'permission_callback'))->toBe(array_fill(0, 2, [SettingsAccess::class, 'allowed']))
        ->and(array_column($routes, 'show_in_index'))->toBe([false, false]);
})->with(['portcullis/v1/settings', 'portcullis/v1/pending']);

it('lets administrators in, and only the network ones on a multisite', function (bool $multisite, array $capabilities, bool $allowed): void {
    Wp::$multisite = $multisite;
    Wp::$capabilities = array_values(array_filter($capabilities, is_string(...)));

    expect(SettingsAccess::allowed())->toBe($allowed);
})->with([
    [false, ['manage_options'], true],
    [false, ['edit_posts'], false],
    [true, ['manage_options'], false],
    [true, ['manage_network_options'], true],
]);

it('refuses an application password', function (): void {
    Wp::$capabilities = ['manage_options'];
    Admin::$applicationPassword = 'uuid';

    expect(SettingsAccess::allowed())->toBeFalse();
});

it('saves and answers with the new state, merged with what was saved before', function (): void {
    Login::$currentUser = account(1, 'administrator', true)->ID;
    update_option('portcullis_two_factor', ['grace_days' => 3]);

    $answer = settingsRoutes()->save(posting(['enabled' => true, 'require_roles' => ['administrator']]));

    expect(get_option('portcullis_two_factor'))->toBe(['grace_days' => 3, 'enabled' => true, 'require_roles' => ['administrator']])
        ->and($answer)->toHaveKey('settings.enabled.value', true)
        ->and(settingsRoutes()->read())->toHaveKey('settings.require_roles.value', ['administrator']);
});

it('explains a refusal and saves nothing', function (array $file, array $changes, string $message): void {
    Login::$currentUser = account(1)->ID;

    $answer = settingsRoutes($file)->save(posting($changes));

    assert($answer instanceof WP_Error);

    expect($answer->errors['portcullis_refused'][0])->toContain($message)
        ->and($answer->error_data['portcullis_refused'])->toBe(['status' => 422])
        ->and(get_option('portcullis_two_factor'))->toBeFalse();
})->with([
    [['enabled' => true], ['enabled' => false], 'This setting is decided'],
    [[], ['grace_days' => 'x'], 'One of the values cannot be used.'],
    [[], ['require_roles' => ['ghost']], 'There is no role named ghost.'],
    [[], ['enabled' => true, 'require_roles' => ['administrator']], 'Set up your own second factor'],
]);

/**
 * @param  array<string, mixed>  $changes
 */
function posting(array $changes): WP_REST_Request
{
    $request = new WP_REST_Request('POST', '/portcullis/v1/settings');
    $request->set_body((string) json_encode($changes));

    return $request;
}

function settingsPage(?string $assets = null): SettingsPage
{
    $exit = static function (): never {
        throw new ResponseSent;
    };

    return $assets === null ? new SettingsPage(new WordPressHookRegistrar, $exit) : new SettingsPage(new WordPressHookRegistrar, $exit, $assets);
}

it('adds the page under Settings, in the network administration on a multisite', function (bool $multisite, string $parent, string $capability, string $hook): void {
    Wp::$multisite = $multisite;
    settingsPage()->register();

    do_action($hook);

    expect(Admin::$pages)->toBe([[$parent, 'Secure login', 'Secure login', $capability, 'portcullis']]);
})->with([
    [false, 'options-general.php', 'manage_options', 'admin_menu'],
    [true, 'settings.php', 'manage_network_options', 'network_admin_menu'],
]);

it('draws a container for the script', function (): void {
    ob_start();
    settingsPage()->render();

    expect((string) ob_get_clean())->toContain('<div id="portcullis-settings"></div>')->toContain('<noscript>');
});

it('loads the compiled screen on its page only', function (bool $multisite, bool $rtl, string $base, string $style): void {
    Wp::$multisite = $multisite;
    Admin::$rtl = $rtl;
    $page = settingsPage();

    $page->enqueue('settings_page_portcullis');
    $page->menu();
    $page->enqueue('index.php');

    expect(Admin::$assets)->toBe([]);

    $page->enqueue('settings_page_portcullis');
    [$script, $inline, $css] = Admin::$assets;

    expect($script[2])->toStartWith($base.'?action=portcullis_asset&portcullis-asset=index.js&ver=')
        ->and($script[3])->toContain('wp-api-fetch', 'wp-components')
        ->and($inline[2])->toStartWith('window.portcullisSettings = {"strings":{"twoFactor":')
        ->and($inline[3])->toBe('before')
        ->and($css[2])->toContain('portcullis-asset='.$style)
        ->and($css[3])->toBe(['wp-components']);
})->with([
    [false, false, 'https://example.test/wp/wp-admin/admin.php', 'style-index.css'],
    [true, true, 'https://example.test/wp/wp-admin/network/admin.php', 'style-index-rtl.css'],
]);

it('loads nothing without a build', function (): void {
    $page = settingsPage('/nowhere');
    $page->menu();
    $page->enqueue('settings_page_portcullis');

    expect(Admin::$assets)->toBe([]);
});

it('sends the compiled files to an administrator', function (string $file): void {
    Wp::$capabilities = ['manage_options'];
    $_GET['portcullis-asset'] = $file;
    ob_start();

    try {
        settingsPage()->send();
    } catch (ResponseSent) {
    }

    $sent = (string) ob_get_clean();
    unset($_GET['portcullis-asset']);

    expect($sent)->toBe(file_get_contents(dirname(__DIR__, 3).'/assets/admin/'.$file));
})->with([['index.js'], ['style-index.css'], ['style-index-rtl.css']]);

it('sends no other file', function (mixed $file): void {
    Wp::$capabilities = ['manage_options'];
    $_GET['portcullis-asset'] = $file;
    ob_start();

    expect(fn () => settingsPage()->send())->toThrow(ResponseSent::class);
    expect((string) ob_get_clean())->toBe('');
    unset($_GET['portcullis-asset']);
})->with([['index.asset.php'], ['../../composer.json'], [null], [['index.js']]]);

it('sends nothing to who may not see the screen', function (): void {
    $_GET['portcullis-asset'] = 'index.js';

    expect(fn () => settingsPage()->send())->toThrow(ResponseSent::class, 'You are not allowed to see this file. 403');
    unset($_GET['portcullis-asset']);
});

it('counts accounts without loading them', function (): void {
    account(1, 'administrator', true);
    account(2);

    $directory = new WordPressAccountDirectory;

    expect($directory->count([]))->toBe(0)
        ->and(Admin::$userQueries)->toBe([])
        ->and($directory->count(['administrator']))->toBe(2)
        ->and($directory->count(['administrator'], true))->toBe(1)
        ->and(Admin::$userQueries[0])->toBe(['role__in' => ['administrator'], 'fields' => 'ID', 'number' => 1, 'count_total' => true])
        ->and(Admin::$userQueries[2]['meta_query'])->toBe(['relation' => 'AND', ['key' => '_portcullis_totp_secret', 'compare' => 'NOT EXISTS'], ['key' => '_portcullis_email_factor', 'compare' => 'NOT EXISTS'], ['key' => '_portcullis_method', 'compare' => 'NOT EXISTS'], ['key' => '_portcullis_passkey', 'compare' => 'NOT EXISTS']]);
});

it('says whether the second step is on when there is nobody to count', function (bool $enabled, string $title): void {
    $status = settingsView(['enabled' => $enabled])->data(account(1, 'editor'))['status'];

    expect($status)->toHaveKey('title', $title)->toHaveKey('detail');
})->with([[true, 'The second step is on'], [false, 'The second step is off']]);

it('lowers the protection only with the password of who has no second factor', function (): void {
    $user = account(1);
    $user->user_pass = password_hash(wp_slash("o'hara"), PASSWORD_BCRYPT);
    Login::$currentUser = 1;
    update_option('portcullis_two_factor', ['enabled' => true]);
    $routes = settingsRoutes();

    $asked = $routes->save(posting(['enabled' => false]));
    $wrong = $routes->save(posting(['enabled' => false, 'confirmation' => 'nope']));
    assert($asked instanceof WP_Error && $wrong instanceof WP_Error);

    expect($asked->errors['portcullis_confirm'][0])->toContain('confirm it is you')
        ->and($wrong->errors['portcullis_confirm'][0])->toContain('not right')
        ->and(get_option('portcullis_two_factor'))->toBe(['enabled' => true]);

    $routes->save(posting(['enabled' => false, 'confirmation' => " o'hara "]));

    expect(get_option('portcullis_two_factor'))->toBe(['enabled' => false]);
});

it('stops answering after too many wrong proofs', function (): void {
    Login::$currentUser = account(1)->ID;
    update_option('portcullis_two_factor', ['enabled' => true]);
    $routes = settingsRoutes();

    foreach (range(1, 5) as $attempt) {
        $routes->save(posting(['enabled' => false, 'confirmation' => 'nope'.$attempt]));
    }

    $answer = $routes->save(posting(['enabled' => false, 'confirmation' => 'nope']));
    assert($answer instanceof WP_Error);

    expect($answer->errors['portcullis_confirm'][0])->toContain('Too many');
});

it('asks a code of who has a second factor, and does not take the password for it', function (): void {
    $user = account(1, 'administrator', true);
    $user->user_pass = password_hash('secret', PASSWORD_BCRYPT);
    Login::$currentUser = 1;
    update_option('portcullis_two_factor', ['enabled' => true]);

    $answer = settingsRoutes()->save(posting(['enabled' => false, 'confirmation' => 'secret']));

    expect($answer)->toBeInstanceOf(WP_Error::class)
        ->and(settingsView()->data($user))->toHaveKey('me.proof.secret', false)
        ->and(settingsView()->data(account(2)))->toHaveKey('me.proof.secret', true);
});

it('accepts nothing when wrong answers cannot be counted', function (): void {
    Login::$currentUser = account(1)->ID;
    update_option('portcullis_two_factor', ['enabled' => true]);

    $answer = settingsRoutes(verify: false)->save(posting(['enabled' => false, 'confirmation' => 'x']));

    expect($answer)->toBeInstanceOf(WP_Error::class)->and(get_option('portcullis_two_factor'))->toBe(['enabled' => true]);
});

/**
 * An administrator, an editor and a protected account, all with an email.
 */
function team(): void
{
    foreach ([1 => ['zoe', 'administrator'], 2 => ['abel', 'editor'], 3 => ['mia', 'administrator']] as $id => [$login, $role]) {
        $user = account($id, $role, $id === 3);
        $user->user_login = $login;
        $user->display_name = ucfirst($login);
        $user->user_email = $login.'@example.test';
    }
}

it('lists who has no second factor and where each stands', function (array $file, ?int $started, string $status, bool $overdue): void {
    team();

    if ($started !== null) {
        update_user_meta(1, UserMetaSecondFactorStore::GRACE, (string) $started);
    }

    Login::$currentUser = 1;
    $list = settingsRoutes($file)->pending();

    expect($list)->toBe([
        'rows' => [['name' => 'Zoe', 'login' => 'zoe', 'status' => $status, 'overdue' => $overdue, 'reminded' => null]],
        'more' => null,
    ]);
})->with([
    'nobody has to' => [['enabled' => true], null, 'Not compulsory', false],
    'not signed in yet' => [['enabled' => true, 'require_roles' => ['administrator']], null, 'Not signed in since it became compulsory', false],
    'counting down' => [['enabled' => true, 'require_roles' => ['administrator'], 'grace_days' => 3], 1_000_000 - 86400, '2 days left', false],
    'last second' => [['enabled' => true, 'require_roles' => ['administrator'], 'grace_days' => 1], 1_000_000 - 86399, '1 day left', false],
    'deadline reached' => [['enabled' => true, 'require_roles' => ['administrator'], 'grace_days' => 1], 1_000_000 - 86400, 'Must set it up at next sign-in', true],
]);

it('lists by login, and nobody while the second step is off', function (): void {
    team();

    $on = pendingView(['enabled' => true, 'require_roles' => ['administrator', 'editor']])->data(['administrator', 'editor'], 2);

    expect(array_column($on['rows'], 'login'))->toBe(['abel', 'zoe'])
        ->and(settingsRoutes(['enabled' => false])->pending())->toBe(['rows' => [], 'more' => null])
        ->and(settingsView(['enabled' => false])->concernedRoles())->toBe([]);
});

it('says how many accounts the list leaves out', function (int $total, ?string $more): void {
    team();

    expect(pendingView(['enabled' => true])->data(['administrator'], $total)['more'])->toBe($more);
})->with([[1, null], [2, 'And 1 more account.'], [4, 'And 3 more accounts.']]);

it('shows at most fifty accounts at a time', function (): void {
    foreach (range(1, 51) as $id) {
        account($id);
    }

    Login::$currentUser = 1;
    $list = settingsRoutes(['enabled' => true])->pending();

    expect($list['rows'])->toHaveCount(50)->and($list['more'])->toBe('And 1 more account.');
});

it('reminds once a day those who have no second factor, and nobody else', function (): void {
    team();
    $file = ['enabled' => true, 'require_roles' => ['administrator']];
    Login::$currentUser = 1;

    $first = settingsRoutes($file)->remind();

    expect($first['message'])->toBe('1 reminder sent.')
        ->and($first)->toHaveKey('rows.0.reminded', 'Reminded 0 mins ago')
        ->and(array_column(Login::$mails, 'to'))->toBe(['zoe@example.test'])
        ->and(Login::$mails[0]['subject'])->toContain('Set up your second factor')
        ->and(Login::$mails[0]['message'])->toContain('at your next sign-in', 'Account security')
        ->and(preg_match('/If it was not you|wp-admin|wp-login/', Login::$mails[0]['message']))->toBe(0)
        ->and(did_action('pollora/portcullis/second_factor_reminder_sent'))->toBe(1);

    expect(settingsRoutes($file)->remind()['message'])->toStartWith('No reminder was sent')
        ->and(pendingView($file, 1_000_000 + 86399)->remind(['administrator']))->toStartWith('No reminder was sent')
        ->and(pendingView($file, 1_000_000 + 86400)->remind(['administrator']))->toBe('1 reminder sent.')
        ->and(Login::$mails)->toHaveCount(2);
});

it('says in the reminder how long is left', function (array $file, ?int $started, string $sentence): void {
    team();

    if ($started !== null) {
        update_user_meta(1, UserMetaSecondFactorStore::GRACE, (string) $started);
    }

    pendingView($file)->remind(['administrator']);

    expect(Login::$mails[0]['message'])->toContain($sentence);
})->with([
    [['enabled' => true], null, 'not compulsory'],
    [['enabled' => true, 'require_roles' => ['administrator'], 'grace_days' => 3], 1_000_000, 'You have 3 days left'],
    [['enabled' => true, 'require_roles' => ['administrator'], 'grace_days' => 1], 1_000_000, 'You have 1 day left'],
    [['enabled' => true, 'require_roles' => ['administrator'], 'grace_days' => 0], 1_000_000, 'now compulsory'],
]);

it('does not mark as reminded who received nothing', function (): void {
    team();
    Wp::$usersById[1]->user_email = '';

    expect(pendingView(['enabled' => true])->remind(['administrator']))->toStartWith('No reminder was sent')
        ->and(get_user_meta(1, UserMetaSecondFactorStore::REMINDED, true))->toBe('')
        ->and(did_action('pollora/portcullis/second_factor_reminder_sent'))->toBe(0);
});

it('forgets the reminder with the rest', function (): void {
    $store = new UserMetaSecondFactorStore;
    $store->markReminded(1, 42);

    expect($store->remindedAt(1))->toBe(42);

    $store->forget(1);

    expect($store->remindedAt(1))->toBeNull();
});

it('counts the accounts protected by the Two Factor plugin as protected, when it is there', function (): void {
    team();
    update_user_meta(1, '_two_factor_enabled_providers', serialize(['Two_Factor_Totp']));
    account(4);
    update_user_meta(4, '_two_factor_enabled_providers', 'a:0:{}');
    $with = new WordPressAccountDirectory(true);

    expect($with->count(['administrator'], true))->toBe(2)
        ->and(array_column($with->unprotected(['administrator'], 10), 'id'))->toBe([4])
        ->and((new WordPressAccountDirectory)->count(['administrator'], true))->toBe(1)
        ->and($with->unprotected([], 10))->toBe([]);
});

it('accepts the code of the authenticator app, once', function (): void {
    $user = account(1);
    $secret = TotpSecret::fromBytes('12345678901234567890');
    (new UserMetaSecondFactorStore)->saveTotp(1, (new SodiumSecretCipher(CONFIRM_SECRET))->seal($secret->toBase32(), 1), intdiv(1_000_000, 30) - 5);
    Login::$currentUser = $user->ID;
    update_option('portcullis_two_factor', ['enabled' => true]);
    $code = Totp::codeAt($secret, intdiv(1_000_000, 30));
    $routes = settingsRoutes();

    $routes->save(posting(['enabled' => false, 'confirmation' => $code]));

    expect(get_option('portcullis_two_factor'))->toBe(['enabled' => false]);

    update_option('portcullis_two_factor', ['enabled' => true]);

    expect($routes->save(posting(['enabled' => false, 'confirmation' => $code])))->toBeInstanceOf(WP_Error::class);
});

it('gives the script every word it shows', function (): void {
    $sources = '';

    foreach (glob(dirname(__DIR__, 3).'/admin/src/*.js') ?: [] as $script) {
        $sources .= file_get_contents($script);
    }

    preg_match_all('/strings\.([a-zA-Z]+)/', $sources, $used);
    $given = array_keys(SettingsView::strings());
    $used = array_values(array_unique($used[1]));
    sort($given);
    sort($used);

    expect($given)->toBe($used);
});

it('gives the script every part of the screen', function (): void {
    $data = settingsView(['enabled' => true])->data(account(1));

    expect(array_keys($data))->toBe(['settings', 'roles', 'addedMethods', 'maxGraceDays', 'maxTrustedDays', 'notices', 'adoption', 'status', 'me', 'protections'])
        ->and($data)->toHaveKeys(['settings.enabled.value', 'settings.require_roles.value', 'settings.grace_days.value', 'adoption.total', 'adoption.protected', 'adoption.detail', 'protections.0.name', 'protections.1.detail']);
});

it('answers each method of each route with its own handler', function (): void {
    $routes = settingsRoutes();
    $routes->routes();
    $handlers = array_map(
        static fn (array $declared): array => array_column($declared, 'callback', 'methods'),
        Admin::$routes,
    );

    expect($handlers)->toBe([
        'portcullis/v1/settings' => ['GET' => [$routes, 'read'], 'POST' => [$routes, 'save']],
        'portcullis/v1/pending' => ['GET' => [$routes, 'pending'], 'POST' => [$routes, 'remind']],
    ]);
});

it('draws the title WordPress expects and the container the script fills', function (): void {
    ob_start();
    settingsPage()->render();

    expect(ob_get_clean())->toBe('<div class="wrap"><h1 class="screen-reader-text">Secure login</h1><hr class="wp-header-end"><div id="portcullis-settings"></div><noscript><p>This screen needs JavaScript. The same settings can be written in the environment or the configuration file.</p></noscript></div>');
});

it('writes the whole reminder', function (): void {
    team();

    pendingView(['enabled' => true])->remind(['administrator']);

    expect(Login::$mails[0]['message'])->toBe(
        'An administrator asks you to protect your account with an authenticator app. It is not compulsory for your account, and it is strongly advised.'
        ."\n\nSign in as you usually do, then open your profile and choose Account security.\n\n"
        ."Bee & Co\nhttps://example.test/\n"
    );
});

it('emails the code that confirms lowering the protection to who receives codes by email', function (): void {
    update_option('portcullis_two_factor', ['enabled' => true]);
    $user = account(1);
    $user->user_email = 'ada@example.test';
    (new UserMetaSecondFactorStore)->enableEmail(1);
    Login::$currentUser = 1;
    $store = new UserMetaSecondFactorStore;
    $mailbox = new RecordingMailbox;
    $emails = new EmailCodes($store, new WordPressRecoveryCodeHasher, $mailbox, new FrozenClock(1_000_000));
    $verify = new VerifySecondFactor($store, new SodiumSecretCipher(CONFIRM_SECRET), new WordPressRecoveryCodeHasher, new InMemoryAttemptStore, new DeriveSubjects(str_repeat('s', 32)), new FrozenClock(1_000_000), new RecordingSecondFactorEvents, $emails, new FilteredSecondFactorMethods(new WordPressHookRegistrar));
    $routes = new SettingsRoutes(settingsView(), new ChangeTwoFactorPolicy(resolver([]), new StoredTwoFactorSettings), new WordPressHookRegistrar, pendingView([]), $verify, $emails);

    $asked = $routes->save(posting(['enabled' => false]));

    expect($asked)->toBeInstanceOf(WP_Error::class)
        ->and($mailbox->received)->toHaveCount(1)
        ->and(settingsView()->data($user)['me'])->toMatchArray(['proof' => ['label' => 'Code just sent to you by email, or a recovery code', 'secret' => false]]);

    $saved = $routes->save(posting(['enabled' => false, 'confirmation' => $mailbox->lastCode()]));

    expect($saved)->toBeArray()
        ->and($mailbox->received)->toHaveCount(1)
        ->and(get_site_option('portcullis_two_factor'))->toBe(['enabled' => false]);
});

it('asks the added method of who lowers the protection', function (): void {
    update_option('portcullis_two_factor', ['enabled' => true]);
    $user = account(1);
    (new UserMetaSecondFactorStore)->enableMethod(1, 'sms');
    Login::$currentUser = 1;
    $method = new FakeSecondFactorMethod;
    add_filter('pollora/portcullis/second_factor_methods', fn (): array => [$method]);
    $routes = settingsRoutes();

    expect($routes->save(posting(['enabled' => false])))->toBeInstanceOf(WP_Error::class)
        ->and($method->heard)->toBe([['prompt', 1, false]])
        ->and(settingsView()->data($user)['me'])->toMatchArray(['proof' => ['label' => 'Text message, or a recovery code', 'secret' => false]]);

    expect($routes->save(posting(['enabled' => false, 'confirmation' => 'open sesame'])))->toBeArray()
        ->and(get_site_option('portcullis_two_factor'))->toBe(['enabled' => false]);
});

it('only offers a recovery code to who lost the method of their account', function (): void {
    $user = account(1);
    (new UserMetaSecondFactorStore)->enableMethod(1, 'gone');

    expect(settingsView()->data($user)['me'])->toMatchArray(['proof' => ['label' => 'A recovery code', 'secret' => false]]);
});

it('warns when allowed passkeys cannot work here', function (array $file, bool $library, ?string $loginUrl, array $notices): void {
    $party = $loginUrl === null ? null : PasskeyRelyingParty::at($loginUrl);
    $view = new SettingsView(resolver($file), new WordPressAccountDirectory, new UserMetaSecondFactorStore, throttleShown(), new InMemorySlugProvider(null), new FilteredSecondFactorMethods(new WordPressHookRegistrar), new ScriptedPasskeyVerifier(available: $library), new FixedPasskeyRelyingParty($party));

    expect($view->data(account(1))['notices'])->toBe($notices);
})->with([
    'library missing' => [['enabled' => true], false, 'https://example.test/wp-login.php', ['Passkeys are allowed, but cannot work until the WebAuthn library is installed: composer require web-auth/webauthn-lib.']],
    'not over HTTPS' => [['enabled' => true], true, null, ['Passkeys are allowed, but browsers only offer them to a site served over HTTPS under a domain name.']],
    'both missing, the library first' => [['enabled' => true], false, null, ['Passkeys are allowed, but cannot work until the WebAuthn library is installed: composer require web-auth/webauthn-lib.']],
    'all there' => [['enabled' => true], true, 'https://example.test/wp-login.php', []],
    'passkeys not allowed' => [['enabled' => true, 'methods' => ['totp']], false, null, []],
    'second step off' => [['enabled' => false], false, null, []],
]);

it('offers passkeys among the methods while they are allowed', function (): void {
    expect(settingsView(['enabled' => true])->data(account(1))['settings']['methods']['value'])->toContain('passkey')
        ->and(settingsView(['enabled' => true, 'methods' => ['totp']])->data(account(1))['settings']['methods']['value'])->not->toContain('passkey');
});

it('offers a switch for each registered method, and warns about one nothing registers', function (): void {
    $user = account(1);

    expect(settingsView()->data($user)['addedMethods'])->toBe([]);

    add_filter('pollora/portcullis/second_factor_methods', fn (): array => [new FakeSecondFactorMethod]);
    $data = settingsView(['methods' => ['sms', 'emial']])->data($user);

    expect($data['addedMethods'])->toBe([['id' => 'sms', 'label' => 'Also allow Text message']])
        ->and($data['settings']['methods']['value'])->toBe(['totp', 'recovery_codes', 'sms', 'emial'])
        ->and($data['notices'])->toBe(['The method emial is allowed, but nothing registers it.']);
});

it('saves a registered method once who allows it proved who they are', function (): void {
    update_option('portcullis_two_factor', ['enabled' => true]);
    account(1);
    (new UserMetaSecondFactorStore)->enableMethod(1, 'sms');
    Login::$currentUser = 1;
    add_filter('pollora/portcullis/second_factor_methods', fn (): array => [new FakeSecondFactorMethod]);
    $routes = settingsRoutes();

    expect($routes->save(posting(['methods' => ['sms']])))->toBeInstanceOf(WP_Error::class)
        ->and($routes->save(posting(['methods' => ['sms'], 'confirmation' => 'open sesame'])))->toBeArray()
        ->and(get_site_option('portcullis_two_factor'))->toBe(['enabled' => true, 'methods' => ['sms']]);
});

/**
 * Accounts of passkeys alone, named user2, user3 and so on.
 */
function passkeyAccounts(int $count): void
{
    $store = new UserMetaSecondFactorStore;

    for ($id = 2; $id <= $count + 1; $id++) {
        account($id, 'subscriber');
        $store->addPasskey($id, new Passkey('key'.$id, 'cose', 0, 'example.test', 'Phone', 0));
    }
}

describe('accounts of passkeys alone', function (): void {
    it('refuses to turn passkeys off while they rely on them, naming five and counting the rest', function (int $count, string $named): void {
        update_option('portcullis_two_factor', ['enabled' => true]);
        Login::$currentUser = account(1)->ID;
        passkeyAccounts($count);
        $directory = new WordPressAccountDirectory(false);
        $routes = new SettingsRoutes(settingsView(), new ChangeTwoFactorPolicy(resolver(), new StoredTwoFactorSettings, $directory), new WordPressHookRegistrar, pendingView(), confirming());

        $answer = $routes->save(posting(['methods' => ['totp', 'recovery_codes']]));

        assert($answer instanceof WP_Error);

        expect($answer->errors['portcullis_refused'][0])->toBe('Passkeys cannot be turned off: these accounts sign in with passkeys alone: '.$named.'. Each of them can set up an authenticator app first, or an administrator can run wp portcullis 2fa reset <login>.')
            ->and($answer->error_data['portcullis_refused'])->toBe(['status' => 422])
            ->and(get_option('portcullis_two_factor'))->toBe(['enabled' => true]);
    })->with([
        'one' => [1, 'user2'],
        'five' => [5, 'user2, user3, user4, user5, user6'],
        'six' => [6, 'user2, user3, user4, user5, user6 and 1 more'],
        'eight' => [8, 'user2, user3, user4, user5, user6 and 3 more'],
    ]);

    it('warns while passkeys cannot be used, whatever decided it', function (array $file, bool $library, ?string $loginUrl, int $count, array $notices): void {
        passkeyAccounts($count);
        $party = $loginUrl === null ? null : PasskeyRelyingParty::at($loginUrl);
        $view = new SettingsView(resolver($file), new WordPressAccountDirectory(false), new UserMetaSecondFactorStore, throttleShown(), new InMemorySlugProvider(null), new FilteredSecondFactorMethods(new WordPressHookRegistrar), new ScriptedPasskeyVerifier(available: $library), new FixedPasskeyRelyingParty($party), new WordPressAccountDirectory(false));

        expect($view->data(account(1))['notices'])->toBe($notices);
    })->with([
        'passkeys not allowed' => [['enabled' => true, 'methods' => ['totp']], true, 'https://example.test/wp-login.php', 1, [
            'These accounts sign in with passkeys alone, and passkeys cannot be used here: user2. Until they can, a recovery code is the only way in for them.',
        ]],
        'library missing' => [['enabled' => true], false, 'https://example.test/wp-login.php', 6, [
            'Passkeys are allowed, but cannot work until the WebAuthn library is installed: composer require web-auth/webauthn-lib.',
            'These accounts sign in with passkeys alone, and passkeys cannot be used here: user2, user3, user4, user5, user6 and 1 more. Until they can, a recovery code is the only way in for them.',
        ]],
        'not over HTTPS' => [['enabled' => true], true, null, 1, [
            'Passkeys are allowed, but browsers only offer them to a site served over HTTPS under a domain name.',
            'These accounts sign in with passkeys alone, and passkeys cannot be used here: user2. Until they can, a recovery code is the only way in for them.',
        ]],
        'passkeys usable' => [['enabled' => true], true, 'https://example.test/wp-login.php', 1, []],
        'nobody relies on them' => [['enabled' => true, 'methods' => ['totp']], true, null, 0, []],
        'second step off' => [['enabled' => false], false, null, 1, []],
    ]);
});

it('shows signing in with a passkey alone, and says what keeps it from working', function (array $file, bool $library, ?string $loginUrl, array $notices): void {
    $party = $loginUrl === null ? null : PasskeyRelyingParty::at($loginUrl);
    $view = new SettingsView(resolver($file), new WordPressAccountDirectory, new UserMetaSecondFactorStore, throttleShown(), new InMemorySlugProvider(null), new FilteredSecondFactorMethods(new WordPressHookRegistrar), new ScriptedPasskeyVerifier(available: $library), new FixedPasskeyRelyingParty($party));
    $data = $view->data(account(1));

    expect($data['settings']['passwordless'])->toBe(['value' => true, 'locked' => true, 'from' => 'Set in config/pollora/portcullis.php'])
        ->and($data['notices'])->toBe($notices);
})->with([
    'second factor off' => [['passwordless' => true], true, 'https://example.test/wp-login.php', ['Signing in with a passkey alone is on, but needs the second factor to be on: it does nothing until then.']],
    'passkeys not allowed' => [['enabled' => true, 'passwordless' => true, 'methods' => ['email']], true, 'https://example.test/wp-login.php', ['Signing in with a passkey alone is on, but passkeys are not allowed: it does nothing until they are.']],
    'library missing' => [['enabled' => true, 'passwordless' => true], false, 'https://example.test/wp-login.php', [
        'Passkeys are allowed, but cannot work until the WebAuthn library is installed: composer require web-auth/webauthn-lib.',
        'Signing in with a passkey alone is on, but cannot work until the WebAuthn library is installed: composer require web-auth/webauthn-lib.',
    ]],
    'not over HTTPS' => [['enabled' => true, 'passwordless' => true], true, null, [
        'Passkeys are allowed, but browsers only offer them to a site served over HTTPS under a domain name.',
        'Signing in with a passkey alone is on, but browsers only offer passkeys to a site served over HTTPS under a domain name.',
    ]],
    'nothing wrong' => [['enabled' => true, 'passwordless' => true], true, 'https://example.test/wp-login.php', []],
]);
