<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\PendingAccount;
use Pollora\Portcullis\Port\Out\AccountDirectoryPort;
use WP_User;
use WP_User_Query;

/**
 * Looks accounts up with user queries. On a multisite, those of the current site.
 *
 * An account protected by the Two Factor plugin counts as protected.
 */
final class WordPressAccountDirectory implements AccountDirectoryPort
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

        $query = ['role__in' => $roles, 'fields' => 'ID', 'number' => 1, 'count_total' => true];
        $total = (new WP_User_Query($query))->get_total();

        return $protectedOnly
            ? $total - (new WP_User_Query($query + ['meta_query' => $this->withoutFactor()]))->get_total()
            : $total;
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

        $query = new WP_User_Query(['role__in' => $roles, 'meta_query' => $clauses, 'number' => $limit, 'orderby' => 'login', 'count_total' => false]);
        $accounts = [];

        foreach ($query->get_results() as $user) {
            if ($user instanceof WP_User) {
                $accounts[] = new PendingAccount($user->ID, $user->display_name, $user->user_login, array_values($user->roles));
            }
        }

        return $accounts;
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
}
