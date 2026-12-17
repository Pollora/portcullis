<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use InvalidArgumentException;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\PasswordlessSettingPort;
use Pollora\Portcullis\Port\Out\ThrottleSettingsPort;

/**
 * A test in Tools > Site Health for the sign-in with a passkey alone.
 *
 * Silent while it is off. Once on, it says what keeps it from working, and warns
 * of the one thing that fails without a sign: behind a reverse proxy nobody told
 * the package about, every visitor shares one quota of challenges.
 */
final class PasswordlessHealth
{
    /** Headers a reverse proxy or a CDN adds to the requests it relays. */
    private const array RELAY_HEADERS = ['HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED'];

    public function __construct(
        private readonly PasswordlessSettingPort $setting,
        private readonly ReviewPasswordless $review,
        private readonly ThrottleSettingsPort $throttle,
        private readonly HookRegistrarPort $hooks,
    ) {}

    public function register(): void
    {
        $this->hooks->addFilter('site_status_tests', [$this, 'add'], 10, 1);
    }

    /**
     * @internal Hooked on `site_status_tests`.
     */
    public function add(mixed $tests): mixed
    {
        if (is_array($tests) && is_array($tests['direct'] ?? [])) {
            $tests['direct']['portcullis_passwordless'] = [
                'label' => __('Signing in with a passkey alone', 'portcullis'),
                'test' => [$this, 'result'],
            ];
        }

        return $tests;
    }

    /**
     * @internal Called by Site Health.
     *
     * @return array<string, mixed>
     */
    public function result(): array
    {
        $result = [
            'label' => __('Signing in with a passkey alone is off', 'portcullis'),
            'status' => 'good',
            'badge' => ['label' => __('Security', 'portcullis'), 'color' => 'blue'],
            'description' => '<p>'.esc_html__('Nobody is offered it: passwords and second factors work as before.', 'portcullis').'</p>',
            'actions' => '',
            'test' => 'portcullis_passwordless',
        ];

        if (! $this->setting->enabled()) {
            return $result;
        }

        $problems = array_map(PasswordlessProblemText::of(...), $this->review->problems());

        if ($this->unlistedProxy()) {
            $problems[] = __('This site seems to be behind a reverse proxy or a CDN that Portcullis was not told about: every visitor then shares one quota of challenges, and anyone can use it up. List its addresses in PORTCULLIS_TRUSTED_PROXIES.', 'portcullis');
        }

        if ($problems === []) {
            $result['label'] = __('Signing in with a passkey alone is on', 'portcullis');
            $result['description'] = '<p>'.esc_html__('The login screen offers it, and a passkey signs in without a password or a code.', 'portcullis').'</p>';

            return $result;
        }

        $result['label'] = __('Signing in with a passkey alone needs attention', 'portcullis');
        $result['status'] = 'recommended';
        $result['description'] = '<p>'.implode('</p><p>', array_map(esc_html(...), $problems)).'</p>';

        return $result;
    }

    private function unlistedProxy(): bool
    {
        foreach (self::RELAY_HEADERS as $header) {
            if (isset($_SERVER[$header]) && $_SERVER[$header] !== '') {
                return ! $this->hasProxies();
            }
        }

        return false;
    }

    private function hasProxies(): bool
    {
        try {
            return $this->throttle->settings()->trustedProxies() !== [];
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
