<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\In\WordPress;

use Pollora\Portcullis\Domain\Model\EmailCodeDelivery;
use WP_Error;

/**
 * What a screen says after asking for a code by email.
 */
final class EmailCodeSending
{
    /**
     * @param  bool  $asked  Whether the person asked for it, who then expects an answer.
     */
    public static function report(EmailCodeDelivery $delivery, bool $asked, WP_Error $errors): void
    {
        if ($delivery === EmailCodeDelivery::Failed) {
            $errors->add('portcullis_unsent', __('The code could not be sent. Use a recovery code, or ask an administrator of the site.', 'portcullis'));
        } elseif ($delivery === EmailCodeDelivery::TooMany) {
            $errors->add('portcullis_too_many_codes', __('Several codes were already sent. Use the last one, or wait before asking for another.', 'portcullis'));
        } elseif ($asked) {
            $errors->add('portcullis_sent', $delivery === EmailCodeDelivery::Sent
                ? __('A new code is on its way.', 'portcullis')
                : __('A code was sent less than a minute ago: give it time to arrive.', 'portcullis'), 'message');
        }
    }

    /**
     * Enough of the address to know which mailbox to open, no more.
     */
    public static function masked(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false ? '' : mb_substr($email, 0, 1).'•••'.substr($email, $at);
    }
}
