<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\PendingAccount;
use Pollora\Portcullis\Port\Out\AccountDirectoryPort;
use Pollora\Portcullis\Port\Out\PasskeyOnlyAccountsPort;
use WP_User;
use WP_User_Query;

/**
 * Looks accounts up with user queries. On a multisite, those of the whole network.
 *
 * An account protected by the Two Factor plugin counts as protected.
 */
final class WordPressAccountDirectory implements AccountDirectoryPort, PasskeyOnlyAccountsPort
{
    private const string ELSEWHERE = '_two_factor_enabled_providers';

    /**
     * @param  bool|null  $twoFactorPlugin  Whether that plugin asks its own code, `null` to look.
     */
    public function __construct(private readonly ?bool $twoFactorPlugin = null) {}

    public function count(array $roles, bool $protectedOnly = false): int
    {
        if ($roles === []) {
            return 0;
        }

        $total = $this->total($roles);

        return $protectedOnly ? $total - $this->total($roles, $this->withoutFactor()) : $total;
    }

    public function unprotected(array $roles, int $limit, ?int $remindedBefore = null): array
    {
        if ($roles === []) {
            return [];
        }

        $clauses = $this->withoutFactor();

        if ($remindedBefore !== null) {
            $clauses[] = [
                'relation' => 'OR',
                ['key' => UserMetaSecondFactorStore::REMINDED, 'compare' => 'NOT EXISTS'],
                ['key' => UserMetaSecondFactorStore::REMINDED, 'value' => $remindedBefore, 'compare' => '<=', 'type' => 'NUMERIC'],
            ];
        }

        $page = ['number' => $limit, 'orderby' => 'login', 'count_total' => false];
        $users = (new WP_User_Query($this->holding($roles, $clauses) + $page))->get_results();
        $supers = $this->superAdministrators($roles);

        if ($supers !== []) {
            // Two lists in one: no query matches "holds a role or is one of these".
            $users = array_merge($users, (new WP_User_Query(['blog_id' => 0, 'login__in' => $supers, 'meta_query' => $clauses] + $page))->get_results());
        }

        $accounts = [];

        foreach ($users as $user) {
            if ($user instanceof WP_User) {
                $accounts[$user->ID] = new PendingAccount($user->ID, $user->display_name, $user->user_login, Network::rolesOf($user));
            }
        }

        if ($supers !== []) {
            usort($accounts, static fn (PendingAccount $a, PendingAccount $b): int => strcasecmp($a->login, $b->login));
        }

        return array_slice(array_values($accounts), 0, $limit);
    }

    /**
     * Every account of the installation, whatever its role: any of them may sign in.
     */
    public function passkeyOnlyLogins(int $limit): array
    {
        $query = ['blog_id' => 0, 'meta_query' => $this->passkeysAlone(), 'number' => $limit, 'orderby' => 'login', 'count_total' => false];
        $logins = [];

        foreach ((new WP_User_Query($query))->get_results() as $user) {
            if ($user instanceof WP_User) {
                $logins[] = $user->user_login;
            }
        }

        return $logins;
    }

    public function countPasskeyOnly(): int
    {
        return (new WP_User_Query(['blog_id' => 0, 'meta_query' => $this->passkeysAlone(), 'fields' => 'ID', 'number' => 1, 'count_total' => true]))->get_total();
    }

    /**
     * @param  list<string>  $roles
     * @param  array<int|string, mixed>  $clauses  What else the accounts must match.
     */
    private function total(array $roles, array $clauses = []): int
    {
        $count = ['fields' => 'ID', 'number' => 1, 'count_total' => true];
        $total = (new WP_User_Query($this->holding($roles, $clauses) + $count))->get_total();
        $supers = $this->superAdministrators($roles);

        if ($supers === []) {
            return $total;
        }

        // Add the super administrators the role query did not already count.
        $named = ['login__in' => $supers] + $count;

        return $total
            + (new WP_User_Query(['blog_id' => 0, 'meta_query' => $clauses] + $named))->get_total()
            - (new WP_User_Query($this->holding($roles, $clauses) + $named))->get_total();
    }

    /**
     * @param  list<string>  $roles
     * @param  array<int|string, mixed>  $clauses
     * @return array<string, mixed> Query arguments for the accounts holding one of the roles.
     */
    private function holding(array $roles, array $clauses): array
    {
        if (! is_multisite()) {
            return ['role__in' => $roles] + ($clauses === [] ? [] : ['meta_query' => $clauses]);
        }

        // Without a site, WordPress ignores `role__in`: the roles are matched here.
        $held = Network::holding($roles);

        return ['blog_id' => 0, 'meta_query' => $clauses === [] ? $held : ['relation' => 'AND', $held, $clauses]];
    }

    /**
     * @param  list<string>  $roles
     * @return list<string> Logins counting as administrators whatever role they hold.
     */
    private function superAdministrators(array $roles): array
    {
        return is_multisite() && in_array('administrator', $roles, true)
            ? array_values(array_filter(get_super_admins(), is_string(...)))
            : [];
    }

    /**
     * @return array<int|string, mixed>
     */
    private function withoutFactor(): array
    {
        $clauses = [
            'relation' => 'AND',
            ['key' => UserMetaSecondFactorStore::SECRET, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::EMAIL, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::METHOD, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::PASSKEY, 'compare' => 'NOT EXISTS'],
        ];

        if ($this->twoFactorPlugin ?? class_exists('Two_Factor_Core')) {
            $clauses[] = [
                'relation' => 'OR',
                ['key' => self::ELSEWHERE, 'compare' => 'NOT EXISTS'],
                // An empty list, as the plugin leaves it once everything is unticked.
                ['key' => self::ELSEWHERE, 'value' => 'a:0:{}'],
            ];
        }

        return $clauses;
    }

    /**
     * Passkeys, and none of the methods that give codes: what the screens
     * call passkeys alone, read from the same meta keys as the store.
     *
     * @return array<int|string, mixed>
     */
    private function passkeysAlone(): array
    {
        return [
            'relation' => 'AND',
            // One row per passkey: an OR makes WordPress ask for distinct accounts, each listed and counted once.
            ['relation' => 'OR', ['key' => UserMetaSecondFactorStore::PASSKEY, 'compare' => 'EXISTS']],
            ['key' => UserMetaSecondFactorStore::SECRET, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::EMAIL, 'compare' => 'NOT EXISTS'],
            ['key' => UserMetaSecondFactorStore::METHOD, 'compare' => 'NOT EXISTS'],
        ];
    }
}
