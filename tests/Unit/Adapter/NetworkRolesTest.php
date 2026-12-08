<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\In\WordPress\Account;
use Pollora\Portcullis\Tests\Support\UserMeta;
use Pollora\Portcullis\Tests\Support\Wp;

beforeEach(function (): void {
    Wp::reset();
    UserMeta::reset();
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
