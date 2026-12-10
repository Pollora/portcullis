<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\PasskeyRelyingPartyPort;

/**
 * The site as WordPress serves its sign-in page.
 *
 * Built from the configured address of `wp-login.php`, never from the request:
 * a Host header is whatever the client sent. `PORTCULLIS_PASSKEY_DOMAIN` may name
 * a parent domain, so that keys also work on its other subdomains; keys made
 * for one domain do not work for another.
 */
final class WordPressPasskeyRelyingParty implements PasskeyRelyingPartyPort
{
    public const string DOMAIN = 'PORTCULLIS_PASSKEY_DOMAIN';

    public function __construct(private readonly EnvironmentReader $reader = new EnvironmentReader) {}

    public function relyingParty(): ?PasskeyRelyingParty
    {
        return PasskeyRelyingParty::at(site_url('wp-login.php', 'login_post'), $this->reader->string(self::DOMAIN));
    }
}
