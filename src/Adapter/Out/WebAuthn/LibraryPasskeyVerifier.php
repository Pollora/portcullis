<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WebAuthn;

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyCeremony;
use Pollora\Portcullis\Port\Out\PasskeyVerifierPort;
use Symfony\Component\Uid\Uuid;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Checks answers with web-auth/webauthn-lib, an optional dependency.
 *
 * The options the library checks against are rebuilt from the ceremony: the
 * same challenge, domain and requirements as those the browser was given.
 * Attestation is not asked for, so any authenticator model is accepted.
 */
final class LibraryPasskeyVerifier implements PasskeyVerifierPort
{
    public function isAvailable(): bool
    {
        return class_exists(AuthenticatorAssertionResponseValidator::class);
    }

    public function register(string $answer, PasskeyCeremony $ceremony, string $userHandle): ?Passkey
    {
        try {
            $credential = $this->credential($answer);

            if (! $credential->response instanceof AuthenticatorAttestationResponse) {
                return null;
            }

            $options = PublicKeyCredentialCreationOptions::create(
                PublicKeyCredentialRpEntity::create('', $ceremony->rpId),
                PublicKeyCredentialUserEntity::create('', $userHandle, ''),
                $ceremony->challenge,
                array_map(PublicKeyCredentialParameters::createPk(...), PasskeyCeremony::ALGORITHMS),
                AuthenticatorSelectionCriteria::create(null, AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED, AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED),
                PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            );

            $record = AuthenticatorAttestationResponseValidator::create($this->steps($ceremony)->creationCeremony())
                ->check($credential->response, $options, $ceremony->rpId);
        } catch (Throwable) {
            return null;
        }

        return new Passkey(
            $record->publicKeyCredentialId,
            $record->credentialPublicKey,
            $record->counter,
            $ceremony->rpId,
            '',
            0,
            null,
            array_values(array_filter($record->transports, is_string(...))),
            $record->aaguid->toRfc4122(),
            PasskeyCeremony::discoverableOf($answer),
        );
    }

    public function verify(string $answer, PasskeyCeremony $ceremony, Passkey $key, string $userHandle): ?int
    {
        try {
            $credential = $this->credential($answer);

            if (! $credential->response instanceof AuthenticatorAssertionResponse || ! hash_equals($key->id, $credential->rawId)) {
                return null;
            }

            $options = PublicKeyCredentialRequestOptions::create(
                $ceremony->challenge,
                $ceremony->rpId,
                [PublicKeyCredentialDescriptor::create(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, $key->id)],
                PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            );

            $record = CredentialRecord::create(
                $key->id,
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                $key->transports,
                'none',
                EmptyTrustPath::create(),
                $key->aaguid !== '' && Uuid::isValid($key->aaguid) ? Uuid::fromString($key->aaguid) : Uuid::fromString('00000000-0000-0000-0000-000000000000'),
                $key->publicKey,
                $userHandle,
                $key->counter,
            );

            return AuthenticatorAssertionResponseValidator::create($this->steps($ceremony)->requestCeremony())
                ->check($record, $credential->response, $options, $ceremony->rpId, $userHandle)
                ->counter;
        } catch (Throwable) {
            return null;
        }
    }

    private function credential(string $answer): PublicKeyCredential
    {
        $serializer = (new WebauthnSerializerFactory(AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()])))->create();

        return $serializer->deserialize($answer, PublicKeyCredential::class, 'json');
    }

    private function steps(PasskeyCeremony $ceremony): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory;
        $factory->setAllowedOrigins($ceremony->origins);

        return $factory;
    }
}
