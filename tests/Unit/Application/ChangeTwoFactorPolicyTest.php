<?php

declare(strict_types=1);

use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Domain\Exception\PasskeysStillNeededException;
use Pollora\Portcullis\Domain\Exception\RefusedPolicyChangeException;
use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsWriterPort;
use Pollora\Portcullis\Tests\Support\FixedPasskeyOnlyAccounts;

/**
 * A database layer that remembers what it was asked to save.
 */
final class RememberingSettings implements TwoFactorSettingsLayerPort, TwoFactorSettingsWriterPort
{
    /** @var list<array<string, mixed>> */
    public array $saved = [];

    /**
     * @param  array<string, mixed>  $stored
     */
    public function __construct(private readonly array $stored = []) {}

    public function source(): SettingSource
    {
        return SettingSource::Database;
    }

    /**
     * @return array<string, mixed>
     */
    public function section(): array
    {
        return $this->stored;
    }

    public function save(array $settings): void
    {
        $this->saved[] = $settings;
    }
}

/**
 * @param  array<string, mixed>  $section
 */
function fileFixing(array $section): TwoFactorSettingsLayerPort
{
    return new class($section) implements TwoFactorSettingsLayerPort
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
}

/**
 * @return array{PolicyRefusal, string}|array{}
 */
function refusalOf(Closure $change): array
{
    try {
        $change();
    } catch (RefusedPolicyChangeException $refusal) {
        return [$refusal->reason, $refusal->setting];
    }

    return [];
}

const KNOWN = ['administrator', 'editor'];

function proven(): null
{
    return null;
}

it('saves what it is given, and nothing for nothing', function (): void {
    $database = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);

    $change->change([], ['administrator'], false, KNOWN, proven(...));
    $change->change(['enabled' => true, 'require_roles' => ['editor', 'editor'], 'grace_days' => '3'], ['administrator'], false, KNOWN, proven(...));

    expect($database->saved)->toBe([['enabled' => true, 'require_roles' => ['editor'], 'grace_days' => 3]]);
});

it('accepts a grace from none to a year', function (mixed $days, int $saved): void {
    $database = new RememberingSettings;

    (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database))->change(['grace_days' => $days], [], false, KNOWN, proven(...));

    expect($database->saved)->toBe([['grace_days' => $saved]]);
})->with([[0, 0], [365, 365], ['0', 0]]);

it('refuses what it cannot use, and saves none of the rest', function (array $changes, PolicyRefusal $reason, string $setting): void {
    $database = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);

    expect(refusalOf(fn () => $change->change(['grace_days' => 2] + $changes, [], false, KNOWN, proven(...))))->toBe([$reason, $setting])
        ->and($database->saved)->toBe([]);
})->with([
    [['enabled' => 'yes'], PolicyRefusal::UnusableValue, 'enabled'],
    [['require_roles' => 'editor'], PolicyRefusal::UnusableValue, 'require_roles'],
    [['require_roles' => [3]], PolicyRefusal::UnusableValue, 'require_roles'],
    [['require_roles' => ['edtior']], PolicyRefusal::UnknownRole, 'edtior'],
    [['other' => true], PolicyRefusal::UnusableValue, 'other'],
    [[5 => true], PolicyRefusal::UnusableValue, '5'],
]);

it('refuses a grace out of bounds', function (mixed $days): void {
    $database = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);

    expect(refusalOf(fn () => $change->change(['grace_days' => $days], [], false, KNOWN, proven(...))))->toBe([PolicyRefusal::UnusableValue, 'grace_days']);
})->with([[-1], [366], ['1000'], ['2 days'], [''], [1.5], [null]]);

it('refuses a setting the file decides, whatever the screen sent', function (string $key, mixed $value): void {
    $database = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([fileFixing([$key => $value]), $database]), $database);

    expect(refusalOf(fn () => $change->change([$key => $value], [], true, KNOWN, proven(...))))->toBe([PolicyRefusal::Locked, $key])
        ->and($database->saved)->toBe([]);
})->with([['enabled', false], ['require_roles', []], ['grace_days', 1]]);

it('drops a required role that no longer exists', function (): void {
    $database = new RememberingSettings(['require_roles' => ['gone']]);

    (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database))->change(['require_roles' => ['gone', 'editor']], [], false, KNOWN, proven(...));

    expect($database->saved)->toBe([['require_roles' => ['editor']]]);
});

it('does not let someone without a second factor require it of themselves', function (array $stored, array $changes): void {
    $database = new RememberingSettings($stored);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);

    expect(refusalOf(fn () => $change->change($changes, ['administrator'], false, KNOWN, proven(...))))->toBe([PolicyRefusal::WouldRequireYouFirst, 'require_roles'])
        ->and($database->saved)->toBe([]);

    $change->change($changes, ['administrator'], true, KNOWN, proven(...));

    expect($database->saved)->toBe([$changes]);
})->with([
    'adding their role' => [['enabled' => true], ['require_roles' => ['administrator']]],
    'turning it on over their role' => [['require_roles' => ['administrator']], ['enabled' => true]],
    'both at once' => [[], ['enabled' => true, 'require_roles' => ['administrator']]],
]);

it('leaves them free to change the rest once their role is already required', function (): void {
    $database = new RememberingSettings(['enabled' => true, 'require_roles' => ['administrator']]);

    (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database))->change(['grace_days' => 5], ['administrator'], false, KNOWN, proven(...));

    expect($database->saved)->toBe([['grace_days' => 5]]);
});

it('asks who is saving before lowering the protection', function (array $changes): void {
    $database = new RememberingSettings(['enabled' => true, 'require_roles' => ['editor'], 'grace_days' => 7]);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);
    $refuse = fn (): PolicyRefusal => PolicyRefusal::ConfirmationNeeded;

    expect(refusalOf(fn () => $change->change($changes, [], true, KNOWN, $refuse)))->toBe([PolicyRefusal::ConfirmationNeeded, ''])
        ->and($database->saved)->toBe([]);

    $change->change($changes, [], true, KNOWN, proven(...));

    expect($database->saved)->toBe([$changes]);
})->with([
    'turning it off' => [['enabled' => false]],
    'sparing a role' => [['require_roles' => []]],
    'swapping a role' => [['require_roles' => ['administrator']]],
    'a longer grace' => [['grace_days' => 8]],
]);

it('asks nothing for a change that lowers nothing', function (array $stored, array $changes): void {
    $database = new RememberingSettings($stored);

    (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database))->change($changes, [], true, KNOWN, fn (): PolicyRefusal => PolicyRefusal::ConfirmationNeeded);

    expect($database->saved)->toHaveCount(1);
})->with([
    'a shorter grace' => [['enabled' => true, 'grace_days' => 7], ['grace_days' => 6]],
    'the same grace' => [['enabled' => true, 'grace_days' => 7], ['grace_days' => 7]],
    'one more role' => [['enabled' => true, 'require_roles' => ['editor']], ['require_roles' => ['editor', 'administrator']]],
    'dropping a role that is gone' => [['enabled' => true, 'require_roles' => ['ghost']], ['require_roles' => []]],
    'anything while off' => [['enabled' => false, 'require_roles' => ['editor'], 'grace_days' => 1], ['require_roles' => [], 'grace_days' => 9]],
]);

it('saves a role or a method named twice once, as a list', function (): void {
    $database = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);

    $change->change(['require_roles' => ['editor', 'editor', 'administrator'], 'methods' => ['passkey', 'passkey', 'totp']], ['author'], false, KNOWN, proven(...));

    expect($database->saved)->toBe([['require_roles' => ['editor', 'administrator'], 'methods' => ['passkey', 'totp']]]);
});

it('asks who is saving before allowing codes by email, not before withdrawing them', function (array $stored, array $methods, bool $asks): void {
    $settings = new RememberingSettings($stored);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings);
    $asked = false;

    $change->change(['methods' => $methods], ['editor'], true, ['administrator'], function () use (&$asked): null {
        $asked = true;

        return null;
    });

    expect($asked)->toBe($asks)
        ->and($settings->saved)->toBe([['methods' => array_values(array_unique($methods))]]);
})->with([
    'allowing' => [['enabled' => true], ['totp', 'email', 'email'], true],
    'already allowed' => [['enabled' => true, 'methods' => ['email']], ['email'], false],
    'withdrawing' => [['enabled' => true, 'methods' => ['email']], ['totp'], false],
    'while the second step is off' => [[], ['email'], false],
]);

it('refuses methods it does not know, or that a file decided', function (mixed $methods): void {
    $settings = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings);

    expect(refusalOf(fn () => $change->change(['methods' => $methods], [], true, [], fn (): null => null)))
        ->toBe([PolicyRefusal::UnusableValue, 'methods'])
        ->and($settings->saved)->toBe([]);
})->with(['not a list' => ['email'], 'unknown' => [['sms']], 'not a name' => [[true]]]);

it('does not change methods a file decided', function (): void {
    $settings = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([fileFixing(['methods' => ['totp']]), $settings]), $settings);

    expect(refusalOf(fn () => $change->change(['methods' => ['email']], [], true, [], fn (): null => null)))
        ->toBe([PolicyRefusal::Locked, 'methods']);
});

it('asks who is saving before trusting browsers longer', function (int $current, string $next, bool $asks): void {
    $settings = new RememberingSettings(['enabled' => true, 'trusted_devices_days' => $current]);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings);
    $asked = false;

    $change->change(['trusted_devices_days' => $next], [], true, [], function () use (&$asked): null {
        $asked = true;

        return null;
    });

    expect($asked)->toBe($asks)->and($settings->saved)->toBe([['trusted_devices_days' => (int) $next]]);
})->with(['starting' => [0, '30', true], 'longer' => [30, '31', true], 'as long' => [30, '30', false], 'shorter' => [30, '0', false]]);

it('refuses a trust longer than allowed', function (): void {
    $settings = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings);

    expect(refusalOf(fn () => $change->change(['trusted_devices_days' => 91], [], true, [], fn (): null => null)))
        ->toBe([PolicyRefusal::UnusableValue, 'trusted_devices_days'])
        ->and($settings->saved)->toBe([]);
});

it('asks who is saving before allowing an added method, not before keeping or withdrawing it', function (array $stored, array $methods, bool $asks): void {
    $settings = new RememberingSettings($stored);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings);
    $asked = false;

    $change->change(['methods' => $methods], ['editor'], true, ['administrator'], function () use (&$asked): null {
        $asked = true;

        return null;
    }, ['sms']);

    expect($asked)->toBe($asks)->and($settings->saved)->toBe([['methods' => $methods]]);
})->with([
    'allowing' => [['enabled' => true], ['sms'], true],
    'already allowed' => [['enabled' => true, 'methods' => ['sms']], ['sms', 'totp'], false],
    'withdrawing' => [['enabled' => true, 'methods' => ['sms']], ['totp'], false],
    'while off' => [['enabled' => false], ['sms'], false],
]);

it('refuses a method nothing registers, unless it was already allowed', function (): void {
    $settings = new RememberingSettings(['enabled' => true, 'methods' => ['gone']]);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings);

    expect(refusalOf(fn () => $change->change(['methods' => ['gone', 'emial']], [], true, [], fn (): null => null, ['sms'])))
        ->toBe([PolicyRefusal::UnusableValue, 'methods'])
        ->and($settings->saved)->toBe([]);

    $change->change(['methods' => ['gone', 'sms']], [], true, [], fn (): null => null, ['sms']);

    expect($settings->saved)->toBe([['methods' => ['gone', 'sms']]]);
});

it('saves passkeys as a built-in method, without asking for a confirmation', function (): void {
    $settings = new RememberingSettings(['enabled' => true, 'methods' => ['totp']]);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings);

    $change->change(['methods' => ['totp', 'passkey']], [], true, [], fn (): PolicyRefusal => PolicyRefusal::ConfirmationNeeded);

    expect($settings->saved)->toBe([['methods' => ['totp', 'passkey']]]);
});

describe('turning passkeys off', function (): void {
    it('refuses while accounts sign in with passkeys alone, before asking for any proof', function (array $stored, array $changes): void {
        $settings = new RememberingSettings($stored);
        $accounts = new FixedPasskeyOnlyAccounts(['ada', 'bob']);
        $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings, $accounts);

        try {
            $change->change($changes, [], true, KNOWN, fn (): never => throw new LogicException('No proof is asked for a refused change.'));
            $refusal = null;
        } catch (PasskeysStillNeededException $refusal) {
        }

        expect($refusal?->accounts)->toBe(['ada', 'bob'])
            ->and($refusal?->harmed)->toBe(2)
            ->and($settings->saved)->toBe([]);
    })->with([
        'while the methods are not named' => [['enabled' => true], ['methods' => ['totp', 'recovery_codes']]],
        'while passkeys are named' => [['enabled' => true, 'methods' => ['totp', 'passkey']], ['methods' => ['totp', 'email']]],
        'with a change that lowers the protection too' => [['enabled' => true], ['methods' => ['totp'], 'grace_days' => 30]],
        'while the second step is off' => [['enabled' => false], ['methods' => ['totp']]],
    ]);

    it('names five of them, and counts them all', function (): void {
        $settings = new RememberingSettings(['enabled' => true]);
        $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings, new FixedPasskeyOnlyAccounts(['a', 'b', 'c', 'd', 'e', 'f']));

        try {
            $change->change(['methods' => ['totp']], [], true, KNOWN, proven(...));
            $refusal = null;
        } catch (PasskeysStillNeededException $refusal) {
        }

        expect($refusal?->accounts)->toBe(['a', 'b', 'c', 'd', 'e'])
            ->and($refusal?->harmed)->toBe(6);
    });

    it('turns them off when no account relies on them alone, or nothing can tell', function (?FixedPasskeyOnlyAccounts $accounts): void {
        $settings = new RememberingSettings(['enabled' => true]);

        (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings, $accounts))->change(['methods' => ['totp']], [], true, KNOWN, proven(...));

        expect($settings->saved)->toBe([['methods' => ['totp']]]);
    })->with([
        'nobody' => [new FixedPasskeyOnlyAccounts],
        'no directory' => [null],
    ]);

    it('looks for no account when passkeys stay as they were, or are turned on', function (array $stored, array $changes): void {
        $settings = new RememberingSettings($stored);
        $accounts = new FixedPasskeyOnlyAccounts(['ada']);

        (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$settings]), $settings, $accounts))->change($changes, [], true, KNOWN, proven(...));

        expect($accounts->asked)->toBe(0)
            ->and($settings->saved)->toBe([$changes]);
    })->with([
        'kept on' => [['enabled' => true], ['methods' => ['totp', 'passkey']]],
        'kept on, the methods untouched' => [['enabled' => true], ['grace_days' => 3]],
        'kept off' => [['enabled' => true, 'methods' => ['totp']], ['methods' => ['totp', 'email']]],
        'turned on' => [['enabled' => true, 'methods' => ['totp']], ['methods' => ['totp', 'passkey']]],
    ]);
});

/**
 * @param  array<string, mixed>  $stored
 * @return array{ChangeTwoFactorPolicy, RememberingSettings}
 */
function passwordlessChange(?RememberingSettings $database = null, array $stored = ['enabled' => true]): array
{
    $database ??= new RememberingSettings($stored);

    return [new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database), $database];
}

it('turns signing in with a passkey alone on, once the proof is given', function (): void {
    [$change, $database] = passwordlessChange();
    $asked = 0;

    $change->change(['passwordless' => true], ['administrator'], true, KNOWN, function () use (&$asked): null {
        $asked++;

        return null;
    });

    expect($database->saved)->toBe([['passwordless' => true]])
        ->and($asked)->toBe(1);
});

it('does not turn it on without the proof, and saves nothing', function (): void {
    [$change, $database] = passwordlessChange();

    expect(refusalOf(fn () => $change->change(['passwordless' => true], ['administrator'], true, KNOWN, fn (): PolicyRefusal => PolicyRefusal::ConfirmationNeeded)))->toBe([PolicyRefusal::ConfirmationNeeded, ''])
        ->and($database->saved)->toBe([]);
});

it('turns it off without any proof', function (): void {
    [$change, $database] = passwordlessChange(stored: ['enabled' => true, 'passwordless' => true]);

    $change->change(['passwordless' => false], ['administrator'], true, KNOWN, fn (): PolicyRefusal => PolicyRefusal::ConfirmationNeeded);

    expect($database->saved)->toBe([['passwordless' => false]]);
});

it('turns it on together with what it needs', function (): void {
    [$change, $database] = passwordlessChange(stored: []);

    $change->change(['enabled' => true, 'passwordless' => true], [], true, KNOWN, proven(...));

    expect($database->saved)->toBe([['enabled' => true, 'passwordless' => true]]);
});

it('refuses it while the second factor is off, or passkeys are not allowed', function (array $stored, array $changes): void {
    [$change, $database] = passwordlessChange(stored: $stored);

    expect(refusalOf(fn () => $change->change(['passwordless' => true] + $changes, [], true, KNOWN, proven(...))))->toBe([PolicyRefusal::UnusableValue, 'passwordless'])
        ->and($database->saved)->toBe([]);
})->with([
    'second factor off' => [[], []],
    'turned off with it' => [['enabled' => true], ['enabled' => false]],
    'passkeys not allowed' => [['enabled' => true, 'methods' => ['email']], []],
    'passkeys turned off with it' => [['enabled' => true], ['methods' => ['email']]],
]);

it('refuses what is not a yes or a no', function (): void {
    [$change] = passwordlessChange();

    expect(refusalOf(fn () => $change->change(['passwordless' => 'yes'], [], true, KNOWN, proven(...))))->toBe([PolicyRefusal::UnusableValue, 'passwordless']);
});

it('leaves it to the file or the environment when they fix it', function (): void {
    $database = new RememberingSettings(['enabled' => true]);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([fileFixing(['enabled' => true, 'passwordless' => true]), $database]), $database);

    expect(refusalOf(fn () => $change->change(['passwordless' => false], [], true, KNOWN, proven(...))))->toBe([PolicyRefusal::Locked, 'passwordless']);
});

it('does not ask for a proof again to keep it on', function (): void {
    [$change, $database] = passwordlessChange(stored: ['enabled' => true, 'passwordless' => true]);

    $change->change(['passwordless' => true], [], true, KNOWN, fn (): PolicyRefusal => PolicyRefusal::ConfirmationNeeded);

    expect($database->saved)->toBe([['passwordless' => true]]);
});
