<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * The site as authenticators know it: the domain its passkeys belong to, and the
 * one origin their answers may come from.
 */
final readonly class PasskeyRelyingParty
{
    /**
     * @param  string  $id  Domain the keys belong to (the rpId).
     * @param  string  $origin  Where the sign-in page is served, as `scheme://host[:port]`.
     */
    private function __construct(
        public string $id,
        public string $origin,
    ) {}

    /**
     * The relying party of a sign-in page, `null` where browsers refuse passkeys.
     *
     * Browsers only offer passkeys to pages served over HTTPS, or from localhost,
     * and never to a bare IP address. The domain is the host of the page, unless
     * a parent domain is named, so that the keys also work on its other
     * subdomains. Anything else would be refused by every browser.
     *
     * @param  string  $url  Address of the sign-in page.
     * @param  string|null  $domain  Parent domain the keys should belong to instead.
     */
    public static function at(string $url, ?string $domain = null): ?self
    {
        $parts = parse_url($url);

        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        $local = $host === 'localhost' || str_ends_with($host, '.localhost');

        if ($scheme !== 'https' && ! ($scheme === 'http' && $local)) {
            return null;
        }

        $id = strtolower(trim($domain ?? ''));

        if ($id === '') {
            $id = $host;
        } elseif ($id !== $host && (! str_ends_with($host, '.'.$id) || ! str_contains($id, '.'))) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return new self($id, $scheme.'://'.$host.$port);
    }

    /**
     * A new exchange with an authenticator.
     *
     * @param  string  $challenge  Random bytes, used once.
     */
    public function ceremony(string $challenge): PasskeyCeremony
    {
        return new PasskeyCeremony($challenge, $this->id, [$this->origin]);
    }
}
