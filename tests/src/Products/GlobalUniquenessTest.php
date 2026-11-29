<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Products\Models\Product;
use Illuminate\Database\QueryException;

it('rejects duplicate global product slugs and skus', function (): void {
    OwnerContext::withOwner(null, function (): void {
        Product::withoutEvents(static fn (): Product => Product::query()->create([
            'name' => 'Global One',
            'slug' => 'shared-global',
            'sku' => 'GLOBAL-SKU',
        ]));

        expect(fn () => Product::withoutEvents(static fn (): Product => Product::query()->create([
            'name' => 'Global Two',
            'slug' => 'shared-global',
            'sku' => 'GLOBAL-SKU-2',
        ])))->toThrow(QueryException::class);
    });
});

it('rejects same-owner slug retries before createOrFirst reaches the unique index', function (): void {
    $owner = User::query()->create([
        'name' => 'Idempotent Owner',
        'email' => 'idempotent-owner-products@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($owner, fn (): Product => Product::query()->createOrFirst(
        ['slug' => 'idempotent-owner-slug'],
        ['name' => 'First Product'],
    ));

    expect(fn () => OwnerContext::withOwner($owner, fn (): Product => Product::query()->createOrFirst(
        ['slug' => 'idempotent-owner-slug'],
        ['name' => 'Retry Product'],
    )))->toThrow(InvalidArgumentException::class, 'already used');

    $count = OwnerContext::withOwner($owner, static fn (): int => Product::query()
        ->where('slug', 'idempotent-owner-slug')
        ->count());

    expect($count)->toBe(1);
});

it('scopes product slugs and skus by the owner tuple', function (): void {
    $ownerA = User::query()->create(['name' => 'Owner A', 'email' => 'owner-a-products@example.com', 'password' => 'secret']);
    $ownerB = User::query()->create(['name' => 'Owner B', 'email' => 'owner-b-products@example.com', 'password' => 'secret']);

    $productA = OwnerContext::withOwner($ownerA, fn (): Product => Product::query()->create([
        'name' => 'Owned A', 'slug' => 'shared-owned', 'sku' => 'SHARED-SKU',
    ]));

    $productB = OwnerContext::withOwner($ownerB, fn (): Product => Product::query()->create([
        'name' => 'Owned B', 'slug' => 'shared-owned', 'sku' => 'SHARED-SKU',
    ]));

    expect($productA->owner_type)->toBe($ownerA->getMorphClass())
        ->and($productA->owner_id)->toBe($ownerA->getKey())
        ->and($productB->owner_type)->toBe($ownerB->getMorphClass())
        ->and($productB->owner_id)->toBe($ownerB->getKey())
        ->and($productA->slug)->toBe($productB->slug)
        ->and($productB->sku)->toBe('SHARED-SKU');
});
