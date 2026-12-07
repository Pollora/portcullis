<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Domain\Exception\RefusedPolicyChangeException;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use WP_Error;
use WP_REST_Request;

/**
 * `portcullis/v1/settings`: what the screen reads and saves.
 *
 * The session is authenticated by the REST API itself, which asks for its nonce.
 */
final class SettingsRoutes
{
    public const string NAMESPACE = 'portcullis/v1';

    public function __construct(
        private readonly SettingsView $view,
        private readonly ChangeTwoFactorPolicy $change,
        private readonly HookRegistrarPort $hooks,
    ) {}

    public function register(): void
    {
        $this->hooks->addAction('rest_api_init', [$this, 'routes'], 10, 0);
    }

    /**
     * @internal Hooked on `rest_api_init`.
     */
    public function routes(): void
    {
        register_rest_route(self::NAMESPACE, '/settings', [
            ['methods' => 'GET', 'callback' => [$this, 'read'], 'permission_callback' => [SettingsAccess::class, 'allowed'], 'show_in_index' => false],
            ['methods' => 'POST', 'callback' => [$this, 'save'], 'permission_callback' => [SettingsAccess::class, 'allowed'], 'show_in_index' => false],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        return $this->view->data(wp_get_current_user());
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function save(WP_REST_Request $request): array|WP_Error
    {
        $user = wp_get_current_user();

        try {
            $this->change->change(
                (array) $request->get_json_params(),
                array_values($user->roles),
                $this->view->isProtected($user),
                array_keys($this->view->roles()),
            );
        } catch (RefusedPolicyChangeException $refusedPolicyChangeException) {
            return new WP_Error('portcullis_refused', $this->view->explain($refusedPolicyChangeException), ['status' => 422]);
        }

        return $this->view->data($user);
    }
}
