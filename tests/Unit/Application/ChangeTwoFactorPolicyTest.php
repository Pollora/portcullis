<?php

declare(strict_types=1);

use Pollora\Portcullis\Application\Service\ChangeTwoFactorPolicy;
use Pollora\Portcullis\Application\Service\ResolveTwoFactorPolicy;
use Pollora\Portcullis\Domain\Exception\RefusedPolicyChangeException;
use Pollora\Portcullis\Domain\Model\PolicyRefusal;
use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsWriterPort;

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

it('saves what it is given, and nothing for nothing', function (): void {
    $database = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);

    $change->change([], ['administrator'], false, KNOWN);
    $change->change(['enabled' => true, 'require_roles' => ['editor', 'editor'], 'grace_days' => '3'], ['administrator'], false, KNOWN);

    expect($database->saved)->toBe([['enabled' => true, 'require_roles' => ['editor'], 'grace_days' => 3]]);
});

it('accepts a grace from none to a year', function (mixed $days, int $saved): void {
    $database = new RememberingSettings;

    (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database))->change(['grace_days' => $days], [], false, KNOWN);

    expect($database->saved)->toBe([['grace_days' => $saved]]);
})->with([[0, 0], [365, 365], ['0', 0]]);

it('refuses what it cannot use, and saves none of the rest', function (array $changes, PolicyRefusal $reason, string $setting): void {
    $database = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);

    expect(refusalOf(fn () => $change->change(['grace_days' => 2] + $changes, [], false, KNOWN)))->toBe([$reason, $setting])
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

    expect(refusalOf(fn () => $change->change(['grace_days' => $days], [], false, KNOWN)))->toBe([PolicyRefusal::UnusableValue, 'grace_days']);
})->with([[-1], [366], ['1000'], ['2 days'], [''], [1.5], [null]]);

it('refuses a setting the file decides, whatever the screen sent', function (string $key, mixed $value): void {
    $database = new RememberingSettings;
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([fileFixing([$key => $value]), $database]), $database);

    expect(refusalOf(fn () => $change->change([$key => $value], [], true, KNOWN)))->toBe([PolicyRefusal::Locked, $key])
        ->and($database->saved)->toBe([]);
})->with([['enabled', false], ['require_roles', []], ['grace_days', 1]]);

it('drops a required role that no longer exists', function (): void {
    $database = new RememberingSettings(['require_roles' => ['gone']]);

    (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database))->change(['require_roles' => ['gone', 'editor']], [], false, KNOWN);

    expect($database->saved)->toBe([['require_roles' => ['editor']]]);
});

it('does not let someone without a second factor require it of themselves', function (array $stored, array $changes): void {
    $database = new RememberingSettings($stored);
    $change = new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database);

    expect(refusalOf(fn () => $change->change($changes, ['administrator'], false, KNOWN)))->toBe([PolicyRefusal::WouldRequireYouFirst, 'require_roles'])
        ->and($database->saved)->toBe([]);

    $change->change($changes, ['administrator'], true, KNOWN);

    expect($database->saved)->toBe([$changes]);
})->with([
    'adding their role' => [['enabled' => true], ['require_roles' => ['administrator']]],
    'turning it on over their role' => [['require_roles' => ['administrator']], ['enabled' => true]],
    'both at once' => [[], ['enabled' => true, 'require_roles' => ['administrator']]],
]);

it('leaves them free to change the rest once their role is already required', function (): void {
    $database = new RememberingSettings(['enabled' => true, 'require_roles' => ['administrator']]);

    (new ChangeTwoFactorPolicy(new ResolveTwoFactorPolicy([$database]), $database))->change(['grace_days' => 5], ['administrator'], false, KNOWN);

    expect($database->saved)->toBe([['grace_days' => 5]]);
});
