<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Application\Service\AnonymousPasskeyChallenges;
use Pollora\Portcullis\Application\Service\LimitPasskeyChallenges;
use Pollora\Portcullis\Application\Service\SignInWithoutPassword;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\ClockPort;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\LoginStepPort;
use Pollora\Portcullis\Port\Out\PasskeyLoginTokenPort;
use RuntimeException;

/**
 * Offers to sign in with a passkey on the login form, and hands its script the
 * challenge to sign.
 *
 * The form itself carries no challenge: the script asks for one at
 * `wp-login.php?action=portcullis_passkey_options`, so that a page nobody can
 * answer (no script, no WebAuthn) costs no storage. The answer comes back with
 * the login form, for {@see PasswordlessLogin}.
 */
final class PasskeyLoginButton
{
    /**
     * `action` of `wp-login.php` that gives a challenge.
     */
    public const string ACTION = 'portcullis_passkey_options';

    /**
     * @param  string  $passkeyScript  Path of the script that asks the browser for a passkey.
     */
    public function __construct(
        private readonly PasswordlessLogin $login,
        private readonly SignInWithoutPassword $signIn,
        private readonly LimitPasskeyChallenges $limit,
        private readonly PasskeyLoginTokenPort $token,
        private readonly LoginStepPort $step,
        private readonly ClockPort $clock,
        private readonly HookRegistrarPort $hooks,
        private readonly string $passkeyScript = __DIR__.'/../../../../assets/passkey.js',
    ) {}

    public function register(): void
    {
        $this->hooks->addAction('login_form', [$this, 'render'], 10, 0);
        $this->hooks->addAction('login_form_'.self::ACTION, [$this, 'options'], 10, 0);
    }

    /**
     * @internal Hooked on `login_form`, inside the form. Hidden until the script finds it can be used.
     */
    public function render(): void
    {
        if (! $this->login->offer() instanceof PasskeyRelyingParty) {
            return;
        }

        echo '<div id="portcullis_passwordless" data-options="'.esc_url(site_url('wp-login.php?action='.self::ACTION, 'login_post')).'" hidden style="clear:both;padding-top:16px">'
            .'<button type="button" class="button button-large" style="width:100%">'.esc_html__('Sign in with a passkey', 'portcullis').'</button>'
            .'<p role="status" hidden style="margin-top:8px"'
            .' data-waiting="'.esc_attr__('Follow the instructions of your browser.', 'portcullis').'"'
            .' data-cancelled="'.esc_attr__('No passkey was used. Try again, or sign in with your password.', 'portcullis').'"'
            .' data-unavailable="'.esc_attr__('A passkey cannot be used right now. Sign in with your password.', 'portcullis').'"></p>'
            .'<input type="hidden" name="'.esc_attr(PasswordlessLogin::FIELD).'" value="">'
            .'</div>'
            .'<script>'.file_get_contents($this->passkeyScript).'</script>';
    }

    /**
     * Answers the script with what `navigator.credentials.get()` is given, and
     * keeps the token of the challenge in the browser.
     *
     * The request must carry a header of its own, which another site cannot send
     * without being allowed to: it could otherwise use up the challenges of a
     * visitor's address.
     *
     * @internal Hooked on `login_form_portcullis_passkey_options`.
     */
    public function options(): never
    {
        $party = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_SERVER['HTTP_X_PORTCULLIS'] ?? '') === 'passkey'
            ? $this->login->offer()
            : null;

        if (! $party instanceof PasskeyRelyingParty) {
            $this->answer(403);
        }

        try {
            $given = $this->limit->allows() ? $this->signIn->options($party) : null;
        } catch (RuntimeException $runtimeException) {
            error_log('[portcullis] passkey challenge not given: '.$runtimeException->getMessage());

            $this->answer(503);
        }

        if ($given === null) {
            $this->answer(429);
        }

        $this->token->give($given['token'], $this->clock->now() + AnonymousPasskeyChallenges::LIFETIME);
        $this->answer(200, $given['options']);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function answer(int $status, array $body = []): never
    {
        status_header($status);

        if (! headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }

        echo wp_json_encode((object) $body, JSON_UNESCAPED_SLASHES);

        $this->step->stop();
    }
}
