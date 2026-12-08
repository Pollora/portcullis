<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Port\Out\LoginStepPort;
use WP_Error;

/**
 * Draws a screen inside the WordPress login page, with its look and whatever a
 * theme did to it.
 */
final class LoginPage
{
    public function __construct(private readonly LoginStepPort $step) {}

    /**
     * @param  string  $html  Body of the screen, already escaped.
     * @param  bool  $interim  Whether the screen sits in the session-expired overlay.
     */
    public function draw(string $title, string $html, WP_Error $errors = new WP_Error, bool $interim = false): never
    {
        $GLOBALS['interim_login'] = $interim;

        login_header($title, '', $errors);

        echo $html;

        login_footer();

        $this->step->stop();
    }

    /**
     * Tells the session-expired overlay of the editor that it can close.
     */
    public function closeOverlay(): never
    {
        $GLOBALS['interim_login'] = 'success';

        login_header('', '<p class="message">'.esc_html__('You have logged in successfully.', 'portcullis').'</p>');
        echo '</div></body></html>';

        $this->step->stop();
    }
}
