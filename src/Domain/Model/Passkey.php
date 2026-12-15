<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * A passkey or security key an account proves itself with: the public half of
 * a key pair whose private half never leaves the person's device.
 *
 * Nothing here is secret. What is kept guards against a copied key (the
 * counter) and lets people tell their keys apart (the name, the dates).
 */
final readonly class Passkey
{
    /**
     * Longest name people can give a key.
     */
    public const int NAME_LENGTH = 64;

    /**
     * @param  string  $id  Credential identifier, as the authenticator chose it (bytes).
     * @param  string  $publicKey  The public key, COSE-encoded (bytes).
     * @param  int  $counter  Signature counter last seen, 0 for authenticators that keep none.
     * @param  string  $rpId  Domain the key was created for: it works there only.
     * @param  string  $name  What the person called it, plain text.
     * @param  int  $createdAt  When it was added.
     * @param  int|null  $usedAt  When it last proved the account, `null` if never.
     * @param  list<string>  $transports  How the browser reaches it (usb, nfc, ble, internal, hybrid).
     * @param  string  $aaguid  Model of the authenticator, as it declared it.
     * @param  bool|null  $discoverable  Whether the authenticator keeps the key itself, so that it can be offered
     *                                   without the account being named; `null` when it was never told (keys made
     *                                   before this was recorded).
     */
    public function __construct(
        public string $id,
        public string $publicKey,
        public int $counter,
        public string $rpId,
        public string $name,
        public int $createdAt,
        public ?int $usedAt = null,
        public array $transports = [],
        public string $aaguid = '',
        public ?bool $discoverable = null,
    ) {}

    /**
     * The name people give, trimmed, on one line and of a bounded length; a
     * default when nothing is left.
     */
    public static function nameFrom(string $typed, string $default): string
    {
        $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $typed));

        return $name === '' ? $default : mb_substr($name, 0, self::NAME_LENGTH);
    }

    /**
     * Whether a counter reported at sign-in may follow the one kept.
     *
     * Authenticators that keep no counter always report 0. Otherwise the counter
     * must go up: a value already seen means the key was copied.
     */
    public function accepts(int $counter): bool
    {
        return ($counter === 0 && $this->counter === 0) || $counter > $this->counter;
    }

    /**
     * Whether the key may be offered without naming the account: not when its
     * authenticator said it does not keep it. A key whose authenticator never
     * said is given the benefit of the doubt, and the sign-in tells.
     */
    public function mayOpenAlone(): bool
    {
        return $this->discoverable !== false;
    }

    /**
     * The same key after it proved the account.
     */
    public function usedAt(int $counter, int $now): self
    {
        return new self($this->id, $this->publicKey, $counter, $this->rpId, $this->name, $this->createdAt, $now, $this->transports, $this->aaguid, $this->discoverable);
    }

    /**
     * Base64url without padding, as WebAuthn writes binary values.
     */
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * The bytes of a base64url value, `null` when it is not one.
     */
    public static function decode(string $encoded): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*$/D', $encoded) !== 1 || strlen($encoded) % 4 === 1) {
            return null;
        }

        $bytes = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
