<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\Admin\ImportRoutes;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\ImportView;
use Pollora\Portcullis\Adapter\In\WordPress\Admin\SettingsAccess;
use Pollora\Portcullis\Adapter\Out\WordPress\FileTwoFactorSettings;
use Pollora\Portcullis\Adapter\Out\WordPress\SodiumSecretCipher;
use Pollora\Portcullis\Adapter\Out\WordPress\TwoFactorPluginFactors;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressHookRegistrar;
use Pollora\Portcullis\Application\Service\ImportLegacyFactors;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Tests\Support\Admin;
use Pollora\Portcullis\Tests\Support\FrozenClock;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\UserMeta;
use Pollora\Portcullis\Tests\Support\Wp;

if (is_string(getenv('PORTCULLIS_WP_LOAD')) && getenv('PORTCULLIS_WP_LOAD') !== '') {
    return;
}

beforeEach(function (): void {
    Wp::reset();
    Admin::reset();
    UserMeta::reset();
    $this->factors = new InMemorySecondFactorStore;
});

function importView(InMemorySecondFactorStore $factors, bool $enabled = true, bool $active = true, ?string $secret = 'a-secret-long-enough-to-take-factors-over'): ImportView
{
    $policy = new ResolveTwoFactorPolicy([new FileTwoFactorSettings(fn (): array => ['two_factor' => ['enabled' => $enabled]])]);
    $import = new ImportLegacyFactors(new TwoFactorPluginFactors, $factors, new SodiumSecretCipher($secret), new FrozenClock(3_000_000));

    return new ImportView($import, $policy, $active);
}

/**
 * @return array{detail: string, advice: string|null, ready: bool, rows: list<array{name: string, login: string, reason: string}>, more: string|null, plugins: string|null}
 */
function shownPanel(ImportView $view): array
{
    return $view->data()['panel'] ?? throw new LogicException('No panel is shown.');
}

/**
 * @return array{list<string>, mixed} Messages and data of the refusal.
 */
function importRefusal(mixed $answer): array
{
    if (! $answer instanceof WP_Error) {
        throw new LogicException('Nothing was refused.');
    }

    return [array_values($answer->errors['portcullis_refused'] ?? []), $answer->error_data['portcullis_refused'] ?? null];
}

function emailOnly(int $id, string $login = 'ada'): void
{
    Wp::$usersById[$id] = new WP_User($id, $login);
    UserMeta::$rows[$id]['_two_factor_enabled_providers'] = [['Two_Factor_Email']];
}

function untakeable(int $id, string $login, string $provider = 'Two_Factor_FIDO'): void
{
    Wp::$usersById[$id] = new WP_User($id, $login);
    Wp::$usersById[$id]->display_name = ucfirst($login);
    UserMeta::$rows[$id]['_two_factor_enabled_providers'] = [[$provider]];
}

it('says nothing, and asks for no key, on a site that never had the plugin', function (): void {
    expect(importView($this->factors, secret: null)->data())->toBe(['panel' => null]);
});

it('proposes to take the accounts over', function (): void {
    emailOnly(7);

    expect(importView($this->factors)->data())->toBe(['panel' => [
        'detail' => '1 account can keep its second factor, with nothing to set up again.',
        'advice' => 'Take them over first, then deactivate Two Factor.',
        'ready' => true,
        'rows' => [],
        'more' => null,
        'plugins' => null,
    ]])->and($this->factors->usesEmail(7))->toBeFalse();
});

it('has nothing to add to the proposal once the plugin is deactivated', function (): void {
    emailOnly(7);
    emailOnly(8, 'bob');

    expect(importView($this->factors, active: false)->data()['panel'])
        ->toMatchArray(['detail' => '2 accounts can keep their second factor, with nothing to set up again.', 'advice' => null, 'ready' => true]);
});

it('names who cannot be taken over, and why', function (bool $active, string $advice): void {
    emailOnly(7);
    untakeable(8, 'bob', 'Two_Factor_Backup_Codes');
    UserMeta::$rows[8]['_two_factor_backup_codes'] = [['only']];
    untakeable(9, 'eve', 'Two_Factor_Totp');
    untakeable(10, 'mia');

    $panel = shownPanel(importView($this->factors, active: $active));

    expect($panel['advice'])->toBe($advice)
        ->and($panel['ready'])->toBeTrue()
        ->and($panel['plugins'])->toBeNull()
        ->and($panel['rows'])->toBe([
            ['name' => 'Bob', 'login' => 'bob', 'reason' => 'Only has backup codes'],
            ['name' => 'Eve', 'login' => 'eve', 'reason' => 'Its authenticator key cannot be used'],
            ['name' => 'Mia', 'login' => 'mia', 'reason' => 'Uses a method that cannot be taken over'],
        ]);
})->with([
    'plugin running' => [true, 'Deal with the accounts below before deactivating Two Factor, or they will sign in with their password alone.'],
    'plugin gone' => [false, 'Ask the accounts below to set a second factor up: until then their password is all it takes.'],
]);

it('lists fifty of them and counts the rest', function (int $accounts, ?string $more): void {
    foreach (range(1, $accounts) as $id) {
        untakeable($id, 'user'.$id);
    }

    $panel = shownPanel(importView($this->factors));

    expect($panel['detail'])->toBe($accounts.' accounts cannot be taken over.')
        ->and($panel['ready'])->toBeFalse()
        ->and($panel['rows'])->toHaveCount(50)
        ->and($panel['rows'][0]['login'])->toBe('user1')
        ->and($panel['more'])->toBe($more);
})->with([[50, null], [51, 'And 1 more account.'], [52, 'And 2 more accounts.']]);

it('tells to turn the second step on before anything, and takes nothing over until then', function (): void {
    emailOnly(7);
    $view = importView($this->factors, enabled: false);
    $off = 'Turn the second step on first, and keep Two Factor active until then: nothing is asked here while it is off.';

    expect($view->data()['panel'])->toMatchArray(['advice' => $off, 'ready' => false]);

    expect(importRefusal($view->run()))->toBe([[$off], ['status' => 422]])
        ->and($this->factors->usesEmail(7))->toBeFalse();
});

it('asks for the encryption key instead of failing', function (): void {
    emailOnly(7);
    $view = importView($this->factors, secret: null);
    $missing = 'Set a long enough PORTCULLIS_SECRET first: the authenticator keys are stored encrypted with it.';

    expect($view->data())->toBe(['panel' => [
        'detail' => 'The Two Factor plugin holds second factors that can be taken over.',
        'advice' => $missing,
        'ready' => false,
        'rows' => [],
        'more' => null,
        'plugins' => null,
    ]]);

    expect(importRefusal($view->run()))->toBe([[$missing], ['status' => 422]]);
});

it('takes the accounts over and then leads to the plugins', function (bool $multisite, string $url): void {
    Wp::$multisite = $multisite;
    emailOnly(7);
    emailOnly(8, 'bob');
    $routes = new ImportRoutes(importView($this->factors), new WordPressHookRegistrar);

    expect($routes->import())->toBe(['message' => '2 accounts taken over.', 'panel' => [
        'detail' => 'Every second factor of the plugin has been taken over.',
        'advice' => 'Deactivate Two Factor: the codes are then asked here. Sign in to check, then delete the plugin, which erases the keys it kept unencrypted.',
        'ready' => false,
        'rows' => [],
        'more' => null,
        'plugins' => $url,
    ]])
        ->and($this->factors->usesEmail(7))->toBeTrue()
        ->and($routes->import())->toHaveKey('message', 'Nothing was left to take over.');
})->with([
    'one site' => [false, 'https://example.test/wp/wp-admin/plugins.php'],
    'network' => [true, 'https://example.test/wp/wp-admin/network/plugins.php'],
]);

it('goes quiet once everything is taken over and the plugin gone', function (): void {
    emailOnly(7);
    $view = importView($this->factors, active: false);

    expect($view->run())->toBe('1 account taken over.')
        ->and($view->data())->toBe(['panel' => null]);
});

it('does not send to the plugins while nothing would ask for the codes here', function (): void {
    emailOnly(7);
    $this->factors->enableEmail(7);

    expect(shownPanel(importView($this->factors, enabled: false))['plugins'])->toBeNull();
});

it('serves the proposal to who administers the settings, and hands a refusal back', function (): void {
    emailOnly(7);
    $routes = new ImportRoutes(importView($this->factors, enabled: false), new WordPressHookRegistrar);
    $routes->register();
    do_action('rest_api_init');
    $declared = Admin::$routes['portcullis/v1/import'];

    expect(array_column($declared, 'callback', 'methods'))->toBe(['GET' => [$routes, 'read'], 'POST' => [$routes, 'import']])
        ->and(array_column($declared, 'permission_callback'))->toBe(array_fill(0, 2, [SettingsAccess::class, 'allowed']))
        ->and(array_column($declared, 'show_in_index'))->toBe([false, false])
        ->and($routes->read())->toHaveKey('panel.ready', false)
        ->and($routes->import())->toBeInstanceOf(WP_Error::class);
});
