<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\AccountDirectoryPort;
use WP_User_Query;

/**
 * Counts accounts with a user query. On a multisite, those of the current site.
 */
final class WordPressAccountDirectory implements AccountDirectoryPort
{
    public function count(array $roles, bool $protectedOnly = false): int
    {
        if ($roles === []) {
            return 0;
        }

        $query = ['role__in' => $roles, 'fields' => 'ID', 'number' => 1, 'count_total' => true];

        if ($protectedOnly) {
            $query['meta_key'] = UserMetaSecondFactorStore::SECRET;
            $query['meta_compare'] = 'EXISTS';
        }

        return (new WP_User_Query($query))->get_total();
    }
}
