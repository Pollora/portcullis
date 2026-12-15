<?php

declare(strict_types=1);

use Pollora\Portcullis\Domain\Model\Passkey;
use Pollora\Portcullis\Port\Out\PasskeyStorePort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/*
 * The behaviour every PasskeyStorePort implementation must reproduce.
 *
 * @param  string  $dataset  Name of a dataset yielding `Closure(): array{PasskeyStorePort&SecondFactorStorePort, int, int}`:
 *                           a store and the IDs of two accounts.
 */
function passkeyStoreContract(string $dataset): void
{
    $key = static fn (string $id, string $name = 'Laptop', int $counter = 0): Passkey => new Passkey($id, "\x01\x02cose\x00\xff", $counter, 'example.com', $name, 1000, null, ['internal', 'hybrid'], '00000000-0000-0000-0000-000000000000');

    it('keeps the passkeys of each account apart, binary values and quotes included', function (Closure $make) use ($key): void {
        /** @var PasskeyStorePort&SecondFactorStorePort $store */
        [$store, $user, $other] = $make();

        expect($store->passkeys($user))->toBe([])
            ->and($store->hasSecondFactor($user))->toBeFalse()
            ->and($store->addPasskey($user, $key("\x00id\xfe", 'Ada\'s "phone" \\ é')))->toBeTrue()
            ->and($store->addPasskey($user, $key('second')))->toBeTrue();

        expect($store->passkeys($user))->toEqual([$key("\x00id\xfe", 'Ada\'s "phone" \\ é'), $key('second')])
            ->and($store->hasSecondFactor($user))->toBeTrue()
            ->and($store->passkeys($other))->toBe([])
            ->and($store->hasSecondFactor($other))->toBeFalse();
    })->with($dataset);

    it('refuses a second key of the same identifier', function (Closure $make) use ($key): void {
        [$store, $user, $other] = $make();
        $store->addPasskey($user, $key('same'));

        expect($store->addPasskey($user, $key('same', 'Other')))->toBeFalse()
            ->and($store->passkeys($user))->toHaveCount(1)
            ->and($store->addPasskey($other, $key('same')))->toBeTrue();
    })->with($dataset);

    it('removes one key once, and leaves the others', function (Closure $make) use ($key): void {
        [$store, $user] = $make();
        $store->addPasskey($user, $key('first'));
        $store->addPasskey($user, $key('second'));

        expect($store->removePasskey($user, 'first'))->toBeTrue()
            ->and($store->removePasskey($user, 'first'))->toBeFalse()
            ->and($store->passkeys($user))->toEqual([$key('second')]);
    })->with($dataset);

    it('replaces a key only as it was read', function (Closure $make) use ($key): void {
        [$store, $user] = $make();
        $read = $key('first', counter: 5);
        $store->addPasskey($user, $read);
        $store->addPasskey($user, $key('second'));
        $used = $read->usedAt(6, 2000);

        expect($store->replacePasskey($user, $read, $used))->toBeTrue()
            ->and($store->replacePasskey($user, $read, $read->usedAt(7, 2001)))->toBeFalse()
            ->and($store->passkeys($user))->toEqual([$used, $key('second')]);
    })->with($dataset);

    it('replaces nothing that is missing, or with another key', function (Closure $make) use ($key): void {
        [$store, $user] = $make();
        $store->addPasskey($user, $key('first'));

        expect($store->replacePasskey($user, $key('missing'), $key('missing')->usedAt(1, 2)))->toBeFalse()
            ->and($store->replacePasskey($user, $key('first'), $key('other')))->toBeFalse()
            ->and($store->passkeys($user))->toEqual([$key('first')]);
    })->with($dataset);

    it('gives each account a lasting handle of its own', function (Closure $make): void {
        [$store, $user, $other] = $make();
        $handle = $store->passkeyUserHandle($user);

        expect(strlen($handle))->toBe(32)
            ->and($store->passkeyUserHandle($user))->toBe($handle)
            ->and($store->passkeyUserHandle($other))->not->toBe($handle);
    })->with($dataset);

    it('forgets the passkeys and the handle with the rest', function (Closure $make) use ($key): void {
        [$store, $user, $other] = $make();
        $store->addPasskey($user, $key('first'));
        $store->addPasskey($other, $key('first'));
        $handle = $store->passkeyUserHandle($user);

        $store->forget($user);

        expect($store->passkeys($user))->toBe([])
            ->and($store->hasSecondFactor($user))->toBeFalse()
            ->and($store->passkeyUserHandle($user))->not->toBe($handle)
            ->and($store->passkeys($other))->toHaveCount(1);
    })->with($dataset);

    it('keeps the passkeys when the account chooses another second factor', function (Closure $make) use ($key): void {
        [$store, $user] = $make();
        $store->addPasskey($user, $key('first'));

        $store->saveTotp($user, 'v1:sealed', 100);
        $store->enableEmail($user);
        $store->enableMethod($user, 'sms');

        expect($store->passkeys($user))->toEqual([$key('first')]);
    })->with($dataset);

    it('gives a challenge to exactly one taker, quotes and backslashes included', function (Closure $make): void {
        [$store, $user, $other] = $make();
        $challenge = 'enrol:"a\\b":c';

        expect($store->passkeyChallenge($user))->toBeNull();

        $store->savePasskeyChallenge($user, 'earlier');
        $store->savePasskeyChallenge($user, $challenge);

        expect($store->passkeyChallenge($user))->toBe($challenge)
            ->and($store->passkeyChallenge($other))->toBeNull()
            ->and($store->takePasskeyChallenge($user, 'earlier'))->toBeFalse()
            ->and($store->takePasskeyChallenge($other, $challenge))->toBeFalse()
            ->and($store->takePasskeyChallenge($user, $challenge))->toBeTrue()
            ->and($store->takePasskeyChallenge($user, $challenge))->toBeFalse()
            ->and($store->passkeyChallenge($user))->toBeNull();
    })->with($dataset);

    it('finds the account a handle belongs to, and none other', function (Closure $make): void {
        [$store, $user, $other] = $make();
        $handle = $store->passkeyUserHandle($user);
        $otherHandle = $store->passkeyUserHandle($other);

        expect($store->userIdForHandle($handle))->toBe($user)
            ->and($store->userIdForHandle($otherHandle))->toBe($other)
            ->and($store->userIdForHandle(random_bytes(32)))->toBeNull()
            ->and($store->userIdForHandle(''))->toBeNull()
            ->and($store->userIdForHandle(substr($handle, 0, 31)))->toBeNull()
            ->and($store->userIdForHandle($handle.'x'))->toBeNull();
    })->with($dataset);

    it('forgets the handle with the rest', function (Closure $make): void {
        [$store, $user] = $make();
        $handle = $store->passkeyUserHandle($user);

        $store->forget($user);

        expect($store->userIdForHandle($handle))->toBeNull();
    })->with($dataset);

    it('remembers whether a key can be offered alone, and what it was never told', function (Closure $make): void {
        [$store, $user] = $make();
        $with = static fn (string $id, ?bool $discoverable): Passkey => new Passkey($id, 'cose', 0, 'example.com', 'Key', 1, null, [], '', $discoverable);

        $store->addPasskey($user, $with('yes', true));
        $store->addPasskey($user, $with('no', false));
        $store->addPasskey($user, $with('unknown', null));

        expect(array_map(static fn (Passkey $stored): ?bool => $stored->discoverable, $store->passkeys($user)))->toBe([true, false, null])
            ->and($store->replacePasskey($user, $with('no', false), $with('no', false)->usedAt(1, 5)))->toBeTrue()
            ->and($store->passkeys($user)[1]->discoverable)->toBeFalse();
    })->with($dataset);

    it('forgets the challenge with the rest', function (Closure $make): void {
        [$store, $user] = $make();
        $store->savePasskeyChallenge($user, 'pending');

        $store->forget($user);

        expect($store->passkeyChallenge($user))->toBeNull();
    })->with($dataset);
}
