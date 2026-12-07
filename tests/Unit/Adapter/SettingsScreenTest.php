<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsAccess;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsPage;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsRoutes;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsView;
use Pollora\Portcullis\Adapter\Out\WordPress\EnvironmentTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\StoredTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressAccountDirectory;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\DeriveSubjects;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\InvalidThrottlePolicyException;
use Pollora\Portcullis\Domain\Model\ThrottlePolicy;
use Pollora\Portcullis\Domain\Model\ThrottleSettings;
use Pollora\Portcullis\Port\Out\ThrottleSettingsPort;
use Pollora\Portcullis\Tests\Support\Admin;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemoryAttemptStore;
use Pollora\Portcullis\Tests\Support\InMemorySlugProvider;
use Pollora\Portcullis\Tests\Support\Login;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;
use Pollora\Portcullis\Tests\Support\ResponseSent;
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
    return new SettingsView(resolver($file), new WordPressAccountDirectory, new UserMetaSecondFactorStore, $throttle ?? throttleShown(), new InMemorySlugProvider($slug));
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
    ])
        ->and($data['roles'])->toBe([['slug' => 'administrator', 'name' => 'Administrator'], ['slug' => 'editor', 'name' => 'Editor']])
        ->and($data['maxGraceDays'])->toBe(365)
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

function confirming(): VerifySecondFactor
{
    return new VerifySecondFactor(
        new UserMetaSecondFactorStore,
        SodiumSecretCipher::fromEnvironment(),
        new WordPressRecoveryCodeHasher,
        new InMemoryAttemptStore,
        new DeriveSubjects(str_repeat('s', 32)),
        new FrozenClock(1_000_000),
        new RecordingSecondFactorEvents,
    );
}

/**
 * @param  array<string, mixed>  $file
 */
function settingsRoutes(array $file = [], bool $verify = true): SettingsRoutes
{
    return new SettingsRoutes(settingsView($file), new ChangeTwoFactorPolicy(resolver($file), new StoredTwoFactorSettings), new WordPressHookRegistrar, $verify ? confirming() : null);
}

it('declares its two routes behind the permission check, out of the index', function (): void {
    settingsRoutes()->register();
    do_action('rest_api_init');

    $routes = Admin::$routes['portcullis/v1/settings'];

    expect(array_column($routes, 'methods'))->toBe(['GET', 'POST'])
        ->and(array_column($routes, 'permission_callback'))->toBe(array_fill(0, 2, [SettingsAccess::class, 'allowed']))
        ->and(array_column($routes, 'show_in_index'))->toBe([false, false]);
});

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
        ->and(Admin::$userQueries[1]['meta_key'])->toBe('_portcullis_totp_secret')
        ->and(Admin::$userQueries[1]['meta_compare'])->toBe('EXISTS');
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
