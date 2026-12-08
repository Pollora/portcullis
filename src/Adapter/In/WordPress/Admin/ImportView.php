<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use Pollora\Portcullis\Application\Service\ImportLegacyFactors;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Model\ImportOutcome;
use WP_Error;
use WP_User;

/**
 * What the settings screen proposes to a site coming from the Two Factor plugin,
 * and the order to do it in: second step on, take over, then deactivate.
 */
final class ImportView
{
    private const int LISTED = 50;

    /**
     * @param  bool|null  $pluginActive  Whether Two Factor is running, `null` to look.
     */
    public function __construct(
        private readonly ImportLegacyFactors $legacy,
        private readonly ResolveTwoFactorPolicy $policy,
        private readonly ?bool $pluginActive = null,
    ) {}

    /**
     * `panel` is `null` when there is nothing left to say.
     *
     * @return array{panel: array{detail: string, advice: string|null, ready: bool, rows: list<array{name: string, login: string, reason: string}>, more: string|null, plugins: string|null}|null}
     */
    public function data(): array
    {
        try {
            $outcomes = $this->legacy->import(true);
        } catch (MissingEncryptionKeyException) {
            return ['panel' => [
                'detail' => __('The Two Factor plugin holds second factors that can be taken over.', 'portcullis'),
                'advice' => $this->missingKey(),
                'ready' => false,
                'rows' => [],
                'more' => null,
                'plugins' => null,
            ]];
        }

        $ready = $this->taken($outcomes);
        $refused = array_filter($outcomes, static fn (ImportOutcome $outcome): bool => $outcome->isRefusal());
        $active = $this->pluginActive ?? class_exists('Two_Factor_Core');

        // The plugin leaves its data behind when deactivated: that alone is not news.
        if ($outcomes === [] || ($ready === 0 && $refused === [] && ! $active)) {
            return ['panel' => null];
        }

        $enabled = $this->policy->resolve()->policy->enabled;
        $done = $ready === 0 && $refused === [];
        $more = count($refused) - self::LISTED;

        return ['panel' => [
            'detail' => match (true) {
                /* translators: %d: number of accounts. */
                $ready > 0 => sprintf(_n('%d account can keep its second factor, with nothing to set up again.', '%d accounts can keep their second factor, with nothing to set up again.', $ready, 'portcullis'), $ready),
                /* translators: %d: number of accounts. */
                $refused !== [] => sprintf(_n('%d account cannot be taken over.', '%d accounts cannot be taken over.', count($refused), 'portcullis'), count($refused)),
                default => __('Every second factor of the plugin has been taken over.', 'portcullis'),
            },
            'advice' => match (true) {
                ! $enabled => $this->stepOff(),
                $refused !== [] && $active => __('Deal with the accounts below before deactivating Two Factor, or they will sign in with their password alone.', 'portcullis'),
                $refused !== [] => __('Ask the accounts below to set a second factor up: until then their password is all it takes.', 'portcullis'),
                $done => __('Deactivate Two Factor: the codes are then asked here. Sign in to check, then delete the plugin, which erases the keys it kept unencrypted.', 'portcullis'),
                $active => __('Take them over first, then deactivate Two Factor.', 'portcullis'),
                default => null,
            },
            'ready' => $enabled && $ready > 0,
            'rows' => $this->rows(array_slice($refused, 0, self::LISTED, true)),
            'more' => $more > 0
                /* translators: %d: number of accounts. */
                ? sprintf(_n('And %d more account.', 'And %d more accounts.', $more, 'portcullis'), $more)
                : null,
            'plugins' => $done && $enabled ? (is_multisite() ? network_admin_url('plugins.php') : admin_url('plugins.php')) : null,
        ]];
    }

    /**
     * Takes the second factors over. Refused while nothing would ask for them.
     */
    public function run(): string|WP_Error
    {
        if (! $this->policy->resolve()->policy->enabled) {
            return new WP_Error('portcullis_refused', $this->stepOff(), ['status' => 422]);
        }

        try {
            $taken = $this->taken($this->legacy->import());
        } catch (MissingEncryptionKeyException) {
            return new WP_Error('portcullis_refused', $this->missingKey(), ['status' => 422]);
        }

        return $taken === 0
            ? __('Nothing was left to take over.', 'portcullis')
            /* translators: %d: number of accounts. */
            : sprintf(_n('%d account taken over.', '%d accounts taken over.', $taken, 'portcullis'), $taken);
    }

    /**
     * @param  array<int, ImportOutcome>  $outcomes
     */
    private function taken(array $outcomes): int
    {
        return count(array_filter($outcomes, static fn (ImportOutcome $outcome): bool => $outcome === ImportOutcome::App || $outcome === ImportOutcome::Email));
    }

    /**
     * @param  array<int, ImportOutcome>  $refused
     * @return list<array{name: string, login: string, reason: string}>
     */
    private function rows(array $refused): array
    {
        $rows = [];

        foreach ($refused as $userId => $outcome) {
            $user = get_userdata($userId);

            // Deleted since the accounts were read.
            if (! $user instanceof WP_User) {
                continue;
            }

            $rows[] = [
                'name' => $user->display_name,
                'login' => $user->user_login,
                'reason' => match ($outcome) {
                    ImportOutcome::BackupCodesOnly => __('Only has backup codes', 'portcullis'),
                    ImportOutcome::UnreadableKey => __('Its authenticator key cannot be used', 'portcullis'),
                    default => __('Uses a method that cannot be taken over', 'portcullis'),
                },
            ];
        }

        return $rows;
    }

    private function stepOff(): string
    {
        return __('Turn the second step on first, and keep Two Factor active until then: nothing is asked here while it is off.', 'portcullis');
    }

    private function missingKey(): string
    {
        return __('Set a long enough PORTCULLIS_SECRET first: the authenticator keys are stored encrypted with it.', 'portcullis');
    }
}
