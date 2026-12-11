<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\Account;
use Pollora\Portcullis\Adapter\Out\WordPress\Network;
use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Adapter\Out\WordPress\WordPressAccountDirectory;
use Pollora\Portcullis\Application\Service\AccountFactors;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Tests\Support\Admin;
use Pollora\Portcullis\Tests\Support\UserMeta;
use Pollora\Portcullis\Tests\Support\Wp;

beforeEach(function (): void {
    Wp::reset();
    UserMeta::reset();
    Admin::reset();
    $this->previous = $GLOBALS['wpdb'] ?? null;
    $GLOBALS['wpdb'] = new wpdb;
    $this->user = new WP_User(7, 'ada');
    $this->user->roles = ['subscriber'];
});

afterEach(function (): void {
    $GLOBALS['wpdb'] = $this->previous;
});

it('reads the roles of the site on a single site', function (): void {
    UserMeta::$rows[7]['wp_2_capabilities'] = [['administrator' => true]];
    Wp::$sitesOfUser[7] = [2 => false];

    expect(Account::roles($this->user))->toBe(['subscriber']);
});

it('gathers the roles of every site of a network, whichever one the sign-on uses', function (): void {
    Wp::$multisite = true;
    Wp::$sitesOfUser[7] = [1 => false, 2 => false, 3 => true];
    UserMeta::$rows[7]['wp_capabilities'] = [['administrator' => true]];
    UserMeta::$rows[7]['wp_2_capabilities'] = [['subscriber' => true, 'editor' => false]];
    // Closed for now, and it can be opened again.
    UserMeta::$rows[7]['wp_3_capabilities'] = [['shop_manager' => true]];

    expect(Account::roles($this->user))->toBe(['subscriber', 'administrator', 'shop_manager']);
});

it('counts a super administrator as an administrator, with no role anywhere', function (): void {
    Wp::$multisite = true;
    $user = new WP_User(1, 'root');

    expect(Account::roles($user))->toBe(['administrator'])
        ->and(Account::roles(new WP_User(8, 'nobody')))->toBe([]);
});

/**
 * An account of the network, with its roles written site by site.
 *
 * @param  array<int, string>  $sites  Role by site.
 */
function member(int $id, string $login, array $sites = [], bool $protected = false): WP_User
{
    $user = new WP_User($id, $login);
    // What WordPress says on the current site, the main one.
    $user->roles = isset($sites[1]) ? [$sites[1]] : [];
    Wp::$usersById[$id] = $user;
    Wp::$sitesOfUser[$id] = array_fill_keys(array_keys($sites), false);

    foreach ($sites as $site => $role) {
        UserMeta::$rows[$id][($site === 1 ? 'wp_' : 'wp_'.$site.'_').'capabilities'] = [[$role => true]];
    }

    if ($protected) {
        update_user_meta($id, UserMetaSecondFactorStore::SECRET, 'sealed');
    }

    return $user;
}

/**
 * Site 150 is past the default limit of a site query.
 */
function network(): void
{
    Wp::$multisite = true;
    Wp::$sites = [1, ...range(2, 150)];
    Wp::$superAdmins = ['root', 'zoe'];

    member(1, 'root');
    member(2, 'ada', [150 => 'administrator']);
    member(3, 'bob', [1 => 'editor'], true);
    member(4, 'cleo', [2 => 'administrator', 150 => 'shop_manager'], true);
    // Counted once, as an administrator of a site and as a super administrator.
    member(5, 'zoe', [1 => 'administrator'], true);
}

it('counts the accounts of every site, super administrators included', function (string $role, int $total, int $protected): void {
    network();
    $directory = new WordPressAccountDirectory(false);

    expect($directory->count([$role]))->toBe($total)
        ->and($directory->count([$role], true))->toBe($protected);
})->with([
    'administrators' => ['administrator', 4, 2],
    'a role of one site only' => ['shop_manager', 1, 1],
    'editors' => ['editor', 1, 1],
    'nobody' => ['ghost', 0, 0],
]);

it('lists who is missing across the network, with the roles that hold them', function (): void {
    network();
    member(6, 'yann', [3 => 'editor']);
    $directory = new WordPressAccountDirectory(false);

    $pending = $directory->unprotected(['administrator', 'editor'], 50);

    expect(array_column($pending, 'login'))->toBe(['ada', 'root', 'yann'])
        ->and(array_column($pending, 'roles'))->toBe([['administrator'], ['administrator'], ['editor']])
        ->and(array_column($directory->unprotected(['administrator', 'editor'], 2), 'login'))->toBe(['ada', 'root'])
        ->and(array_column($directory->unprotected(['editor'], 50), 'login'))->toBe(['yann']);
});

it('leaves out of a reminder those just reminded, super administrators too', function (): void {
    network();
    update_user_meta(1, UserMetaSecondFactorStore::REMINDED, '500');
    update_user_meta(2, UserMetaSecondFactorStore::REMINDED, '100');

    expect(array_column((new WordPressAccountDirectory(false))->unprotected(['administrator'], 50, 200), 'login'))->toBe(['ada']);
});

it('names the roles of every site, the current one deciding the name', function (): void {
    Wp::$multisite = true;
    Wp::$sites = [1, 150];
    Admin::$roles = ['administrator' => 'Administrator'];
    Wp::$blogOptions[150]['wp_150_user_roles'] = [
        'administrator' => ['name' => 'Boss'],
        'shop_manager' => ['name' => 'Shop manager'],
        'broken' => 'not a role',
    ];

    expect(Network::roleNames())->toBe(['administrator' => 'Administrator', 'shop_manager' => 'Shop manager']);
});

it('does not mistake a role for a longer one that contains its name', function (): void {
    Wp::$multisite = true;
    Wp::$sites = [1];
    member(7, 'ada', [1 => 'editor']);
    member(8, 'bob', [1 => 'shop_editor_assistant']);

    expect((new WordPressAccountDirectory)->count(['editor']))->toBe(1);
});

it('counts with a query that fetches one identifier, whatever the number of accounts', function (): void {
    Admin::$userQueries = [];

    (new WordPressAccountDirectory(false))->count(['editor']);

    expect(Admin::$userQueries)->toBe([['role__in' => ['editor'], 'fields' => 'ID', 'number' => 1, 'count_total' => true]]);
});

it('asks for the accounts it will show, by login, without counting them all', function (): void {
    Admin::$userQueries = [];

    (new WordPressAccountDirectory(false))->unprotected(['editor'], 25);

    expect(array_column(Admin::$userQueries, 'number'))->toBe([25])
        ->and(array_column(Admin::$userQueries, 'orderby'))->toBe(['login'])
        ->and(array_column(Admin::$userQueries, 'count_total'))->toBe([false]);
});

it('queries nothing when no role is required', function (): void {
    Admin::$userQueries = [];
    $directory = new WordPressAccountDirectory(false);

    expect($directory->count([]))->toBe(0)
        ->and($directory->unprotected([], 25))->toBe([])
        ->and(Admin::$userQueries)->toBe([]);
});

it('lists super administrators by login whatever its capitals, within the limit', function (): void {
    network();
    member(6, 'Bob', [1 => 'administrator']);

    expect(array_column((new WordPressAccountDirectory(false))->unprotected(['administrator'], 2), 'login'))->toBe(['ada', 'Bob']);
});

it('counts an account protected by a passkey alone', function (): void {
    network();
    (new UserMetaSecondFactorStore)->addPasskey(2, new Passkey('id', 'key', 0, 'example.com', 'Key', 1));
    $directory = new WordPressAccountDirectory(false);

    expect($directory->count(['administrator'], true))->toBe(3)
        ->and(array_column($directory->unprotected(['administrator'], 50), 'login'))->not->toContain('ada');
});

it('finds the accounts of passkeys alone as the screens tell them, across the network', function (): void {
    network();
    member(6, 'yann', [3 => 'editor']);
    member(7, 'eve');
    member(8, 'finn', [2 => 'subscriber']);
    member(9, 'gus', [3 => 'author']);
    $store = new UserMetaSecondFactorStore;
    $key = static fn (string $id): Passkey => new Passkey($id, 'key', 0, 'example.com', 'Key', 1);

    // Passkeys alone, on the main site, on another site only, and with no role at all.
    $store->addPasskey(2, $key('ada'));
    $store->addPasskey(6, $key('yann'));
    $store->addPasskey(6, $key('yann-2'));
    $store->addPasskey(7, $key('eve'));
    // Passkeys next to an app (bob), codes by email (finn) or an added method (gus).
    $store->addPasskey(3, $key('bob'));
    $store->addPasskey(8, $key('finn'));
    $store->enableEmail(8);
    $store->addPasskey(9, $key('gus'));
    $store->enableMethod(9, 'sms');
    $factors = new AccountFactors($store, $store);
    $directory = new WordPressAccountDirectory(false);

    $alone = array_values(array_map(
        static fn (WP_User $user): string => $user->user_login,
        array_filter(Wp::$usersById, static fn (WP_User $user): bool => $factors->isPasskeyOnly($user->ID)),
    ));
    sort($alone);

    expect($alone)->toBe(['ada', 'eve', 'yann'])
        ->and($directory->passkeyOnlyLogins(50))->toBe($alone)
        ->and($directory->passkeyOnlyLogins(2))->toBe(['ada', 'eve'])
        ->and($directory->countPasskeyOnly())->toBe(3);
});

it('counts the accounts of passkeys alone with a query that fetches one identifier', function (): void {
    Admin::$userQueries = [];

    expect((new WordPressAccountDirectory(false))->countPasskeyOnly())->toBe(0)
        ->and(array_column(Admin::$userQueries, 'blog_id'))->toBe([0])
        ->and(array_column(Admin::$userQueries, 'fields'))->toBe(['ID'])
        ->and(array_column(Admin::$userQueries, 'number'))->toBe([1])
        ->and(array_column(Admin::$userQueries, 'count_total'))->toBe([true])
        // Without an OR, WordPress would count an account once per passkey.
        ->and(array_column(Admin::$userQueries, 'meta_query')[0][0] ?? null)->toBe(['relation' => 'OR', ['key' => UserMetaSecondFactorStore::PASSKEY, 'compare' => 'EXISTS']]);
});

/**
 * The user queries made since the last reset, as WordPress was handed them.
 *
 * @return list<array<string, mixed>>
 */
function queriesMade(): array
{
    return Admin::$userQueries;
}

it('lists the accounts of passkeys alone across the network, by login, without counting them', function (): void {
    Admin::reset();

    (new WordPressAccountDirectory(false))->passkeyOnlyLogins(5);

    expect(queriesMade())->toBe([[
        'blog_id' => 0,
        'meta_query' => [
            'relation' => 'AND',
            ['relation' => 'OR', ['key' => UserMetaSecondFactorStore::PASSKEY, 'compare' => 'EXISTS']],
            ['key' => UserMetaSecondFactorStore::SECRET, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::EMAIL, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::METHOD, 'compare' => 'NOT EXISTS'],
        ],
        'number' => 5,
        'orderby' => 'login',
        'count_total' => false,
    ]]);
});

it('counts the accounts of passkeys alone with the same meta query as it lists them', function (): void {
    Admin::reset();
    $directory = new WordPressAccountDirectory(false);

    $directory->countPasskeyOnly();
    $directory->passkeyOnlyLogins(5);

    expect(queriesMade()[0])->toBe([
        'blog_id' => 0,
        'meta_query' => queriesMade()[1]['meta_query'] ?? null,
        'fields' => 'ID',
        'number' => 1,
        'count_total' => true,
    ]);
});

it('looks for super administrators across the network, by login, with the clauses of the list', function (): void {
    network();
    Admin::reset();

    (new WordPressAccountDirectory(false))->unprotected(['administrator'], 25, 1000);
    $named = queriesMade()[1] ?? [];

    expect($named['blog_id'] ?? null)->toBe(0)
        ->and($named['login__in'] ?? null)->toBe(['root', 'zoe'])
        ->and($named['meta_query'] ?? null)->toBe([
            'relation' => 'AND',
            ['key' => UserMetaSecondFactorStore::SECRET, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::EMAIL, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::METHOD, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::PASSKEY, 'compare' => 'NOT EXISTS'],
            [
                'relation' => 'OR',
                ['key' => UserMetaSecondFactorStore::REMINDED, 'compare' => 'NOT EXISTS'],
                ['key' => UserMetaSecondFactorStore::REMINDED, 'value' => 1000, 'compare' => '<=', 'type' => 'NUMERIC'],
            ],
        ])
        ->and(queriesMade()[0]['blog_id'] ?? null)->toBe(0)
        ->and(queriesMade()[0]['meta_query']['relation'] ?? null)->toBe('AND');
});

it('counts the super administrators across the network', function (): void {
    network();
    Admin::reset();

    (new WordPressAccountDirectory(false))->count(['administrator']);

    expect(array_column(queriesMade(), 'blog_id'))->toBe([0, 0, 0])
        ->and(array_column(queriesMade(), 'login__in'))->toBe([['root', 'zoe'], ['root', 'zoe']]);
});
