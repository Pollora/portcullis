<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use WP_Error;
use WP_REST_Request;

/**
 * `portcullis/v1/import`: apart from the settings, as it reads every account the
 * Two Factor plugin knows about.
 */
final class ImportRoutes
{
    public function __construct(
        private readonly ImportView $view,
        private readonly HookRegistrarPort $hooks,
        private readonly ?IdentityProof $proof = null,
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
     * Takes nothing from the request but the proof: what is taken over is not up
     * to it. Writing the second factors of other accounts asks, like lowering the
     * protection, who is asking to prove it is them.
     *
     * @return array<string, mixed>|WP_Error
     */
    public function import(?WP_REST_Request $request = null): array|WP_Error
    {
        $proof = $request?->get_json_params()['confirmation'] ?? '';
        $refusal = $this->proof instanceof IdentityProof
            ? $this->proof->refusal(wp_get_current_user(), is_string($proof) ? trim($proof) : '')
            // With nothing to check the proof with, nothing is accepted.
            : PolicyRefusal::ConfirmationNeeded;

        if ($refusal instanceof PolicyRefusal) {
            // The screen then asks for the proof.
            return new WP_Error('portcullis_confirm', match ($refusal) {
                PolicyRefusal::ConfirmationRejected => __('That is not right. Nothing was saved.', 'portcullis'),
                PolicyRefusal::ConfirmationLockedOut => __('Too many wrong answers. Wait before trying again.', 'portcullis'),
                default => __('This takes over the second factors of other accounts: confirm it is you.', 'portcullis'),
            }, ['status' => 422]);
        }

        $message = $this->view->run();

        return $message instanceof WP_Error ? $message : ['message' => $message] + $this->view->data();
    }
}
