<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\UserMetaSecondFactorStore;
use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\TwoFactorPolicyPort;
use Pollora\Portcullis\Tests\Support\Wp;
use Pollora\Portcullis\TwoFactor;

function answerWith(?TwoFactorPolicy $policy): void
{
    (new ReflectionProperty(TwoFactor::class, 'policy'))->setValue(null, $policy === null ? null : new class($policy) implements TwoFactorPolicyPort
    {
        public function __construct(private readonly TwoFactorPolicy $policy) {}

        public function policy(): TwoFactorPolicy
        {
            return $this->policy;
        }
    });
}

function accountWithRole(int $id, string $role): void
{
    $user = new WP_User($id, 'jane');
    $user->roles = [$role];
    Wp::$usersById[$id] = $user;
}

afterEach(function (): void {
    answerWith(null);
});

it('says the second factor is off when the package is not booted', function (): void {
    answerWith(null);
    accountWithRole(7, 'administrator');

    expect(TwoFactor::isEnabled())->toBeFalse()
        ->and(TwoFactor::isRequiredFor(7))->toBeFalse();
});

it('says whether the second factor is on', function (bool $enabled): void {
    answerWith(new TwoFactorPolicy($enabled));

    expect(TwoFactor::isEnabled())->toBe($enabled);
})->with(['on' => [true], 'off' => [false]]);

it('says which accounts must have a second factor', function (): void {
    answerWith(new TwoFactorPolicy(true, ['administrator']));
    accountWithRole(7, 'administrator');
    accountWithRole(8, 'subscriber');

    expect(TwoFactor::isRequiredFor(7))->toBeTrue()
        ->and(TwoFactor::isRequiredFor(8))->toBeFalse()
        ->and(TwoFactor::isRequiredFor(99))->toBeFalse();
});

it('says which accounts have set one up', function (): void {
    (new UserMetaSecondFactorStore)->enableEmail(7);

    expect(TwoFactor::isEnrolled(7))->toBeTrue()
        ->and(TwoFactor::isEnrolled(8))->toBeFalse();
});

it('points to the account security screen', function (): void {
    expect(TwoFactor::setupUrl())->toContain('wp-login.php?action=portcullis_security');
});

it('names the required roles only while the second factor is on', function (): void {
    answerWith(null);

    expect(TwoFactor::requiredRoles())->toBe([]);

    answerWith(new TwoFactorPolicy(false, ['editor']));

    expect(TwoFactor::requiredRoles())->toBe([]);

    answerWith(new TwoFactorPolicy(true, ['editor']));

    expect(TwoFactor::requiredRoles())->toBe(['editor']);
});
