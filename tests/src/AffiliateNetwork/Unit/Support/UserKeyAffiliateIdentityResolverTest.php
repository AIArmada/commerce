<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesIdentityDriver;
use AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;

describe('UserKeyIdentityDriver', function (): void {
    test('find resolves a user by key with user coordinates', function (): void {
        $user = User::factory()->create();
        $affiliate = (new UserKeyIdentityDriver)->find((string) $user->getKey());

        expect($affiliate)->not->toBeNull()
            ->and($affiliate->id)->toBe((string) $user->getKey())
            ->and($affiliate->code)->toBe((string) $user->getKey())
            ->and($affiliate->email)->toBe($user->email)
            ->and($affiliate->ownerType)->toBe($user->getMorphClass())
            ->and((string) $affiliate->ownerId)->toBe((string) $user->getKey())
            ->and($affiliate->userId)->toBe((string) $user->getKey());
    });

    test('find returns null for unknown keys', function (): void {
        expect((new UserKeyIdentityDriver)->find('ghost'))->toBeNull();
    });

    test('findAccessible allows scoped and global access but rejects foreign users', function (): void {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $driver = new UserKeyIdentityDriver;

        $scoped = OwnerContext::withOwner($user, fn () => $driver->findAccessible((string) $user->getKey()));
        $global = OwnerContext::withOwner(null, fn () => $driver->findAccessible((string) $user->getKey()));

        $foreign = OwnerContext::withOwner($user, fn () => $driver->findAccessible((string) $other->getKey()));

        expect($scoped?->id)->toBe((string) $user->getKey())
            ->and($global?->id)->toBe((string) $user->getKey())
            ->and($foreign)->toBeNull();
    });

    test('integrated identity does not resolve host users without a canonical affiliate', function (): void {
        $user = User::factory()->create();
        $driver = app(AffiliatesIdentityDriver::class);
        $id = (string) $user->getKey();

        expect($driver->find($id))->toBeNull()
            ->and($driver->findAccessible($id))->toBeNull()
            ->and($driver->accessibleCodes([$id]))->toBe([]);
    });

    test('user-key identity does not require a merchant profile', function (): void {
        $driver = new UserKeyIdentityDriver;

        expect($driver->requiresMerchantProfile())->toBeFalse()
            ->and($driver->hasMerchantProfile('any-id'))->toBeFalse();
    });

    test('engine adapter still wins the container binding when installed', function (): void {
        expect(app(AffiliateIdentityResolver::class))->toBeInstanceOf(AffiliatesIdentityDriver::class);
    });
});
