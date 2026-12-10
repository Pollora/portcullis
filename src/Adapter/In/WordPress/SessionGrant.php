<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Application\Service\PendingLogins;
use Pollora\Portcullis\Domain\Model\PendingLogin;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
use WP_User;

/**
 * Ends a pending sign-on: the one place where the second step opens a session.
 */
final class SessionGrant
{
    public function __construct(
        private readonly PendingLogins $pending,
        private readonly LoginStepPort $step,
        private readonly LoginPage $page,
        private readonly HookRegistrarPort $hooks,
    ) {}

    /**
     * @param  bool  $secondFactor  Whether the second factor was just passed or set up,
     *                              which the session then carries.
     */
    public function grant(WP_User $user, PendingLogin $login, string $token, bool $secondFactor = false): never
    {
        // A second request racing on the same sign-on gets nothing.
        if (! $this->pending->close($token)) {
            $this->restart();
        }

        if ($secondFactor) {
            SecondFactorSession::vouchFor($user->ID, $this->hooks);
        }

        $this->step->takeTokenBack();
        wp_set_auth_cookie($user->ID, $login->remember);
        wp_set_current_user($user->ID);
        $this->hooks->doAction('wp_login', $user->user_login, $user);

        if ($login->interim) {
            $this->page->closeOverlay();
        }

        $this->step->redirect($this->destination($user, $login->redirectTo));
    }

    /**
     * Sends back to the password form.
     */
    public function restart(): never
    {
        $this->step->takeTokenBack();
        $this->step->redirect(wp_login_url());
    }

    /**
     * Same choice as `wp-login.php` after a password sign-on.
     */
    private function destination(WP_User $user, string $requested): string
    {
        $target = wp_validate_redirect($requested, admin_url());
        $filtered = $this->hooks->applyFilters('login_redirect', $target, $requested, $user);
        $target = is_string($filtered) && $filtered !== '' ? $filtered : admin_url();

        if (($target === 'wp-admin/' || $target === admin_url()) && ! user_can($user, 'edit_posts')) {
            return user_can($user, 'read') ? admin_url('profile.php') : home_url();
        }

        return $target;
    }
}
