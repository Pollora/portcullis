<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\TwoFactorPolicy;
use Pollora\Portcullis\Port\Out\HookRegistrarPort;
use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Throwable;

/**
 * Gathers the methods of the `pollora/portcullis/second_factor_methods` filter.
 *
 * Asked each time rather than at boot, so that a theme can still add one.
 */
final class FilteredSecondFactorMethods implements SecondFactorMethodsPort
{
    public const string FILTER = 'pollora/portcullis/second_factor_methods';

    public function __construct(private readonly HookRegistrarPort $hooks) {}

    public function all(): array
    {
        $registered = $this->hooks->applyFilters(self::FILTER, []);
        $methods = [];

        foreach (is_array($registered) ? $registered : [] as $method) {
            $id = $method instanceof SecondFactorMethod ? $this->idOf($method) : null;

            if ($method instanceof SecondFactorMethod && $id !== null && ! isset($methods[$id])) {
                $methods[$id] = new GuardedSecondFactorMethod($method, $id);
            }
        }

        return $methods;
    }

    public function find(string $id): ?SecondFactorMethod
    {
        return $this->all()[$id] ?? null;
    }

    private function idOf(SecondFactorMethod $method): ?string
    {
        try {
            $id = $method->id();
        } catch (Throwable $throwable) {
            error_log('[portcullis] second factor method ignored: '.$throwable::class);

            return null;
        }

        if (preg_match(TwoFactorPolicy::METHOD_NAME, $id) !== 1 || in_array($id, TwoFactorPolicy::BUILT_IN, true)) {
            error_log('[portcullis] second factor method ignored: its identifier is invalid or taken');

            return null;
        }

        return $id;
    }
}
