<?php

declare(strict_types=1);

use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ReviewPasswordless;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Domain\Model\PasswordlessProblem;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;
use Pollora\Portcullis\Tests\Support\FixedPasskeyRelyingParty;
use Pollora\Portcullis\Tests\Support\ScriptedPasskeyVerifier;

/**
 * @param  array<string, mixed>  $section
 */
function reviewed(array $section, bool $library = true, ?PasskeyRelyingParty $party = null): ReviewPasswordless
{
    $layer = new class($section) implements TwoFactorSettingsLayerPort
    {
        /**
         * @param  array<string, mixed>  $values
         */
        public function __construct(private readonly array $values) {}

        public function source(): SettingSource
        {
            return SettingSource::File;
        }

        /**
         * @return array<string, mixed>
         */
        public function section(): array
        {
            return $this->values;
        }
    };

    return new ReviewPasswordless(new ResolveTwoFactorPolicy([$layer]), new ScriptedPasskeyVerifier(available: $library), new FixedPasskeyRelyingParty($party ?? PasskeyRelyingParty::at('https://example.com/wp-login.php')));
}

it('has nothing to say while it is off, whatever else is wrong', function (): void {
    expect(reviewed(['enabled' => false], library: false)->problems())->toBe([]);
});

it('says what keeps it from working', function (array $section, bool $library, PasswordlessProblem $problem): void {
    expect(reviewed($section + ['passwordless' => true], $library)->problems())->toBe([$problem]);
})->with([
    'second factor off' => [['enabled' => false], true, PasswordlessProblem::SecondFactorOff],
    'passkeys not allowed' => [['enabled' => true, 'methods' => ['email']], true, PasswordlessProblem::PasskeysNotAllowed],
    'library missing' => [['enabled' => true], false, PasswordlessProblem::LibraryMissing],
]);

it('says when the site cannot offer passkeys at all', function (): void {
    $review = new ReviewPasswordless(
        new ResolveTwoFactorPolicy([new class implements TwoFactorSettingsLayerPort
        {
            public function source(): SettingSource
            {
                return SettingSource::File;
            }

            /**
             * @return array<string, bool>
             */
            public function section(): array
            {
                return ['enabled' => true, 'passwordless' => true];
            }
        }]),
        new ScriptedPasskeyVerifier,
        new FixedPasskeyRelyingParty(null),
    );

    expect($review->problems())->toBe([PasswordlessProblem::NoSecureDomain]);
});

it('finds nothing wrong when it can work', function (): void {
    expect(reviewed(['enabled' => true, 'passwordless' => true])->problems())->toBe([]);
});

it('does not ask what it has not been given', function (): void {
    $review = new ReviewPasswordless(new ResolveTwoFactorPolicy([new class implements TwoFactorSettingsLayerPort
    {
        public function source(): SettingSource
        {
            return SettingSource::File;
        }

        /**
         * @return array<string, bool>
         */
        public function section(): array
        {
            return ['enabled' => true, 'passwordless' => true];
        }
    }]));

    expect($review->problems())->toBe([]);
});
