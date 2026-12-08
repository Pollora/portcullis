<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use WP_Error;

/**
 * `portcullis/v1/import`: apart from the settings, as it reads every account the
 * Two Factor plugin knows about.
 */
final class ImportRoutes
{
    public function __construct(
        private readonly ImportView $view,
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
        register_rest_route(SettingsRoutes::NAMESPACE, '/import', [
            ['methods' => 'GET', 'callback' => [$this, 'read'], 'permission_callback' => [SettingsAccess::class, 'allowed'], 'show_in_index' => false],
            ['methods' => 'POST', 'callback' => [$this, 'import'], 'permission_callback' => [SettingsAccess::class, 'allowed'], 'show_in_index' => false],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function read(): array
    {
        return $this->view->data();
    }

    /**
     * Takes nothing from the request: what is taken over is not up to it.
     *
     * @return array<string, mixed>|WP_Error
     */
    public function import(): array|WP_Error
    {
        $message = $this->view->run();

        return $message instanceof WP_Error ? $message : ['message' => $message] + $this->view->data();
    }
}
