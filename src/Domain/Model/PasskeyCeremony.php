<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * One exchange with an authenticator: what the browser was asked to sign, and
 * where the answer may come from.
 *
 * Both the options handed to the browser and the check of its answer are built
 * from it, so that they cannot disagree.
 */
final readonly class PasskeyCeremony
{
    /**
     * Signature algorithms accepted, in COSE numbers: ES256, EdDSA, RS256.
     */
    public const array ALGORITHMS = [-7, -8, -257];

    /**
     * Milliseconds the browser waits for the person.
     */
    public const int TIMEOUT = 300_000;

    /**
     * @param  string  $challenge  Random bytes the authenticator signs, used once.
     * @param  string  $rpId  Domain the keys belong to.
     * @param  list<string>  $origins  Where the answer may come from, as `https://host[:port]`.
     */
    public function __construct(
        public string $challenge,
        public string $rpId,
        public array $origins,
    ) {}

    /**
     * What `navigator.credentials.create()` is given, binary values in base64url.
     *
     * The person must be verified (PIN, fingerprint, face), so that the key
     * alone, without its owner, proves nothing. The key is made discoverable
     * when the authenticator can, for a sign-in without password later on.
     *
     * @param  string  $userHandle  Opaque handle of the account (bytes).
     * @param  list<Passkey>  $existing  Keys the account already has, not to be made twice.
     * @return array<string, mixed>
     */
    public function creationOptions(string $siteName, string $userHandle, string $login, string $displayName, array $existing): array
    {
        return [
            'rp' => ['name' => $siteName, 'id' => $this->rpId],
            'user' => ['id' => Passkey::encode($userHandle), 'name' => $login, 'displayName' => $displayName],
            'challenge' => Passkey::encode($this->challenge),
            'pubKeyCredParams' => array_map(static fn (int $alg): array => ['type' => 'public-key', 'alg' => $alg], self::ALGORITHMS),
            'timeout' => self::TIMEOUT,
            'excludeCredentials' => $this->descriptors($existing),
            'authenticatorSelection' => ['residentKey' => 'preferred', 'userVerification' => 'required'],
            'attestation' => 'none',
            'extensions' => ['credProps' => true],
        ];
    }

    /**
     * What `navigator.credentials.get()` is given: the keys of the account that
     * belong to this domain.
     *
     * @param  list<Passkey>  $keys
     * @return array<string, mixed>
     */
    public function requestOptions(array $keys): array
    {
        return [
            'challenge' => Passkey::encode($this->challenge),
            'rpId' => $this->rpId,
            'allowCredentials' => $this->descriptors($keys),
            'userVerification' => 'required',
            'timeout' => self::TIMEOUT,
        ];
    }

    /**
     * Identifier of the key an answer comes from, `null` when it names none.
     */
    public static function credentialOf(string $answer): ?string
    {
        $decoded = json_decode($answer, true);
        $id = is_array($decoded) ? ($decoded['rawId'] ?? $decoded['id'] ?? null) : null;
        $bytes = is_string($id) ? Passkey::decode($id) : null;

        return $bytes === '' ? null : $bytes;
    }

    /**
     * The handle of the account an answer names (`response.userHandle`), `null`
     * when it names none: authenticators give it back for a key they hold
     * themselves.
     */
    public static function userHandleOf(string $answer): ?string
    {
        $decoded = json_decode($answer, true);
        $response = is_array($decoded) ? ($decoded['response'] ?? null) : null;
        $handle = is_array($response) ? ($response['userHandle'] ?? null) : null;
        $bytes = is_string($handle) ? Passkey::decode($handle) : null;

        return $bytes === '' ? null : $bytes;
    }

    /**
     * Whether the authenticator said it keeps the key itself (`credProps.rk`),
     * `null` when it said nothing.
     *
     * Only what the browser reports: it tells how the key may be offered, never
     * whether the key may be trusted.
     */
    public static function discoverableOf(string $answer): ?bool
    {
        $decoded = json_decode($answer, true);
        $results = is_array($decoded) ? ($decoded['clientExtensionResults'] ?? null) : null;
        $properties = is_array($results) ? ($results['credProps'] ?? null) : null;
        $resident = is_array($properties) ? ($properties['rk'] ?? null) : null;

        return is_bool($resident) ? $resident : null;
    }

    /**
     * @param  list<Passkey>  $keys
     * @return list<array<string, mixed>>
     */
    private function descriptors(array $keys): array
    {
        $descriptors = [];

        foreach ($keys as $key) {
            if ($key->rpId === $this->rpId) {
                $descriptors[] = ['type' => 'public-key', 'id' => Passkey::encode($key->id)] + ($key->transports === [] ? [] : ['transports' => $key->transports]);
            }
        }

        return $descriptors;
    }
}
