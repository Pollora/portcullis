<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress\Admin;

use Pollora\Portcullis\Adapter\In\WordPress\Account;
use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\EmailCodes;
use Pollora\Portcullis\Application\Service\VerifySecondFactor;
use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\RefusedPolicyChangeException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;
use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use Pollora\Portcullis\Domain\Model\SecondFactorOutcome;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use WP_Error;
use WP_REST_Request;
use WP_User;

/**
 * `portcullis/v1`: what the screen reads, saves and sends.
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
        private readonly PendingView $pending,
        private readonly ?VerifySecondFactor $verify = null,
        private readonly ?EmailCodes $emails = null,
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
        register_rest_route(self::NAMESPACE, '/pending', [
            ['methods' => 'GET', 'callback' => [$this, 'pending'], 'permission_callback' => [SettingsAccess::class, 'allowed'], 'show_in_index' => false],
            ['methods' => 'POST', 'callback' => [$this, 'remind'], 'permission_callback' => [SettingsAccess::class, 'allowed'], 'show_in_index' => false],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function pending(): array
    {
        return $this->pending->data($this->view->concernedRoles(), $this->view->missing());
    }

    /**
     * Takes nothing from the request: who gets a reminder is not up to it.
     *
     * @return array<string, mixed>
     */
    public function remind(): array
    {
        $message = $this->pending->remind($this->view->concernedRoles());

        return ['message' => $message] + $this->pending();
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

        $changes = (array) $request->get_json_params();
        $proof = $changes['confirmation'] ?? '';
        $proof = is_string($proof) ? trim($proof) : '';
        unset($changes['confirmation']);

        try {
            $this->change->change(
                $changes,
                Account::roles($user),
                $this->view->isProtected($user),
                array_keys($this->view->roles()),
                fn (): ?PolicyRefusal => $this->confirm($user, $proof),
                $this->view->registeredMethods(),
            );
        } catch (RefusedPolicyChangeException $refusedPolicyChangeException) {
            $code = match ($refusedPolicyChangeException->reason) {
                // The screen then asks for the proof.
                PolicyRefusal::ConfirmationNeeded, PolicyRefusal::ConfirmationRejected, PolicyRefusal::ConfirmationLockedOut => 'portcullis_confirm',
                default => 'portcullis_refused',
            };

            return new WP_Error($code, $this->view->explain($refusedPolicyChangeException), ['status' => 422]);
        }

        return $this->view->data($user);
    }

    /**
     * A code from who has a second factor, the password from who has none, both
     * under the limit of wrong answers of the second factor.
     */
    private function confirm(WP_User $user, string $proof): ?PolicyRefusal
    {
        // With nowhere to count the wrong answers, nothing is accepted.
        if (! $this->verify instanceof VerifySecondFactor) {
            return PolicyRefusal::ConfirmationNeeded;
        }

        // The code to type has to reach them first. A code that still works is not replaced.
        if ($this->view->usesEmail($user) && ! $this->verify->isLockedOut($user->ID)) {
            $this->emails?->send($user->ID);
        }

        if (! $this->verify->isLockedOut($user->ID)) {
            $this->view->addedMethod($user)?->prompt($user->ID, false);
        }

        if ($proof === '') {
            return PolicyRefusal::ConfirmationNeeded;
        }

        try {
            $outcome = $this->view->hasOwnFactor($user)
                ? $this->verify->verify($user->ID, $proof)
                // Slashed, as WordPress compares the passwords posted to the login screen.
                : $this->verify->counted($user->ID, static fn (): bool => wp_check_password(wp_slash($proof), Account::passwordHash($user), $user->ID));
        } catch (MissingEncryptionKeyException|UndecryptableSecretException) {
            $outcome = SecondFactorOutcome::Rejected;
        }

        return match ($outcome) {
            SecondFactorOutcome::Passed => null,
            SecondFactorOutcome::Rejected => PolicyRefusal::ConfirmationRejected,
            SecondFactorOutcome::LockedOut => PolicyRefusal::ConfirmationLockedOut,
        };
    }
}
