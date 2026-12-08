<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\LegacyFactor;
use Pollora\Portcullis\Port\Out\LegacyFactorsPort;
use WP_User_Query;

/**
 * Reads the user meta of the Two Factor plugin, unchanged from its 0.9 to its 0.17,
 * whether or not the plugin is still active.
 */
final class TwoFactorPluginFactors implements LegacyFactorsPort
{
    private const string PROVIDERS = '_two_factor_enabled_providers';

    private const string KEY = '_two_factor_totp_key';

    private const string LAST_USED = '_two_factor_totp_last_successful_login';

    private const string BACKUP_CODES = '_two_factor_backup_codes';

    /** Providers an administrator left available, since 0.16. */
    private const string ALLOWED = 'two_factor_enabled_providers';

    public function userIds(): array
    {
        // No site: accounts of a whole network share their meta.
        $query = new WP_User_Query([
            'blog_id' => 0,
            'fields' => 'ID',
            'number' => -1,
            'meta_query' => [['key' => self::PROVIDERS, 'compare' => 'EXISTS']],
        ]);

        return array_values(array_map(intval(...), array_filter($query->get_results(), is_numeric(...))));
    }

    public function find(int $userId): ?LegacyFactor
    {
        $chosen = $this->strings(get_user_meta($userId, self::PROVIDERS, true));

        if ($chosen === []) {
            return null;
        }

        $allowed = get_option(self::ALLOWED, null);
        $asked = $allowed === null ? $chosen : array_values(array_intersect($chosen, $this->strings($allowed)));

        // The plugin falls back to email when everything chosen was withdrawn.
        if ($asked === []) {
            $asked = ['Two_Factor_Email'];
        }

        $key = get_user_meta($userId, self::KEY, true);
        $used = get_user_meta($userId, self::LAST_USED, true);

        return new LegacyFactor(
            in_array('Two_Factor_Totp', $asked, true),
            in_array('Two_Factor_Email', $asked, true),
            is_string($key) ? $key : '',
            is_numeric($used) ? (int) $used : 0,
            in_array('Two_Factor_Backup_Codes', $asked, true) ? $this->strings(get_user_meta($userId, self::BACKUP_CODES, true)) : [],
        );
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
