<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * What became of a request for a code by email.
 */
enum EmailCodeDelivery
{
    case Sent;

    /**
     * The last code still works, and it is too early or unasked to send another.
     */
    case AlreadySent;

    /**
     * Enough codes were sent for now.
     */
    case TooMany;

    /**
     * The email did not leave.
     */
    case Failed;
}
