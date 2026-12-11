<?php

declare(strict_types=1);

use Pollora\Portcullis\Adapter\Out\WordPress\WordPressRecoveryCodeHasher;
use Pollora\Portcullis\Application\Service\AccountFactors;
use Pollora\Portcullis\Application\Service\GenerateRecoveryCodes;
use Pollora\Portcullis\Application\Service\KeepPasskeysOnly;
use Pollora\Portcullis\Application\Service\RenewRecoveryCodes;
use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Domain\Model\PasskeyRelyingParty;
use Pollora\Portcullis\Port\Out\SecondFactorMethod;
use Pollora\Portcullis\Port\Out\SecondFactorMethodsPort;
use Pollora\Portcullis\Tests\Support\FakeSecondFactorMethod;
use Pollora\Portcullis\Tests\Support\InMemorySecondFactorStore;
use Pollora\Portcullis\Tests\Support\RecordingSecondFactorEvents;

beforeEach(function (): void {
    $this->store = new InMemorySecondFactorStore;
    $this->events = new RecordingSecondFactorEvents;
    $this->method = new FakeSecondFactorMethod;
    $this->party = PasskeyRelyingParty::at('https://example.com/wp-login.php');
    $this->standing = new AccountFactors($this->store, $this->store);
    $methods = new class($this->method) implements SecondFactorMethodsPort
    {
        public function __construct(private readonly SecondFactorMethod $method) {}

        public function all(): array
        {
            return [$this->method->id() => $this->method];
        }

        public function find(string $id): ?SecondFactorMethod
        {
            return $id === $this->method->id() ? $this->method : null;
        }
    };
    $this->keep = new KeepPasskeysOnly($this->store, $this->standing, $this->store, $this->events, $methods, new RenewRecoveryCodes(new GenerateRecoveryCodes($this->store, new WordPressRecoveryCodeHasher), $this->events));
    $this->key = new Passkey('credential', 'cose', 0, 'example.com', 'Phone', 0);
});

describe('account factors', function (): void {
    it('has no code method and is not passkey-only without anything', function (): void {
        expect($this->standing->hasCodeMethod(7))->toBeFalse()
            ->and($this->standing->isPasskeyOnly(7))->toBeFalse()
            ->and($this->standing->hasUsablePasskey(7, $this->party))->toBeFalse();
    });

    it('counts an app, codes by email and an added method as code methods', function (Closure $arrange): void {
        $arrange($this->store);
        $this->store->addPasskey(7, $this->key);

        expect($this->standing->hasCodeMethod(7))->toBeTrue()
            ->and($this->standing->isPasskeyOnly(7))->toBeFalse()
            ->and($this->standing->hasCodeMethod(8))->toBeFalse();
    })->with([
        'app' => [fn (InMemorySecondFactorStore $store) => $store->saveTotp(7, 'sealed', 1)],
        'email' => [fn (InMemorySecondFactorStore $store) => $store->enableEmail(7)],
        'added' => [fn (InMemorySecondFactorStore $store) => $store->enableMethod(7, 'sms')],
    ]);

    it('is passkey-only with passkeys and no code method', function (): void {
        $this->store->addPasskey(7, $this->key);

        expect($this->standing->isPasskeyOnly(7))->toBeTrue()
            ->and($this->standing->hasUsablePasskey(7, $this->party))->toBeTrue();
    });

    it('finds a usable passkey only among those of this domain', function (): void {
        $this->store->addPasskey(7, new Passkey('elsewhere', 'cose', 0, 'other.example', 'Laptop', 0));

        expect($this->standing->hasUsablePasskey(7, $this->party))->toBeFalse();

        $this->store->addPasskey(7, $this->key);

        expect($this->standing->hasUsablePasskey(7, $this->party))->toBeTrue();
    });
});

it('does not let an account give up its method', function (Closure $arrange): void {
    $arrange->call($this);
    $hashes = $this->store->recoveryCodeHashes(7);

    expect($this->keep->allows(7, $this->party))->toBeFalse()
        ->and($this->keep->apply(7, $this->party))->toBeNull()
        ->and($this->events->heard)->toBe([])
        ->and($this->store->recoveryCodeHashes(7))->toBe($hashes);
})->with([
    'without a code method' => [function (): void {
        $this->store->addPasskey(7, $this->key);
    }],
    'without a passkey' => [function (): void {
        $this->store->saveTotp(7, 'sealed', 1);
    }],
    'with a passkey of another domain' => [function (): void {
        $this->store->saveTotp(7, 'sealed', 1);
        $this->store->addPasskey(7, new Passkey('elsewhere', 'cose', 0, 'other.example', 'Laptop', 0));
    }],
]);

it('takes the method away, keeps the passkeys and the recovery codes, and says which', function (Closure $arrange, string $removed): void {
    $arrange($this->store);
    $this->store->addPasskey(7, $this->key);
    $this->store->replaceRecoveryCodes(7, ['hash']);

    expect($this->keep->allows(7, $this->party))->toBeTrue()
        ->and($this->keep->apply(7, $this->party))->toBe([])
        ->and($this->standing->isPasskeyOnly(7))->toBeTrue()
        ->and($this->store->passkeys(7))->toBe([$this->key])
        ->and($this->store->recoveryCodeHashes(7))->toBe(['hash'])
        ->and($this->events->heard)->toBe([['codeMethodRemoved', 7, $removed]])
        ->and($this->method->heard)->toBe([]);
})->with([
    'app' => [fn (InMemorySecondFactorStore $store) => $store->saveTotp(7, 'sealed', 1), 'totp'],
    'email' => [fn (InMemorySecondFactorStore $store) => $store->enableEmail(7), 'email'],
]);

it('tells the added method to forget the account', function (): void {
    $this->store->enableMethod(7, 'sms');
    $this->store->addPasskey(7, $this->key);
    $this->store->replaceRecoveryCodes(7, ['hash']);

    expect($this->keep->apply(7, $this->party))->toBe([])
        ->and($this->store->method(7))->toBeNull()
        ->and($this->method->heard)->toBe([['forget', 7, '']])
        ->and($this->events->heard)->toBe([['codeMethodRemoved', 7, 'added']]);
});

it('forgets an added method no longer registered without asking it anything', function (): void {
    $this->store->enableMethod(7, 'gone');
    $this->store->addPasskey(7, $this->key);
    $this->store->replaceRecoveryCodes(7, ['hash']);

    expect($this->keep->apply(7, $this->party))->toBe([])
        ->and($this->store->method(7))->toBeNull()
        ->and($this->method->heard)->toBe([])
        ->and($this->events->heard)->toBe([['codeMethodRemoved', 7, 'added']]);
});

it('makes new recovery codes when none was left', function (): void {
    $this->store->saveTotp(7, 'sealed', 1);
    $this->store->addPasskey(7, $this->key);

    $codes = $this->keep->apply(7, $this->party);

    expect($codes)->toHaveCount(10)
        ->and($this->store->recoveryCodeHashes(7))->toHaveCount(10)
        ->and($this->events->heard)->toBe([['codeMethodRemoved', 7, 'totp'], ['recoveryCodesRenewed', 7]]);
});
