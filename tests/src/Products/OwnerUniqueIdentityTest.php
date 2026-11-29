<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;

beforeEach(function (): void {
    $this->owner = User::query()->create([
        'name' => 'Unique Identity Owner',
        'email' => 'unique-identity-owner@example.com',
        'password' => 'secret',
    ]);
});

it('allows tenant products to reuse a global slug and sku', function (): void {
    $global = OwnerContext::withOwner(null, fn (): Product => Product::factory()->create([
        'slug' => 'shared-identity',
        'sku' => 'SHARED-IDENTITY',
    ]));

    $tenant = OwnerContext::withOwner($this->owner, fn (): Product => Product::factory()->create([
        'slug' => 'shared-identity',
        'sku' => 'SHARED-IDENTITY',
    ]));

    expect($global->isGlobal())->toBeTrue()
        ->and($tenant->owner_type)->toBe($this->owner->getMorphClass())
        ->and((string) $tenant->owner_id)->toBe((string) $this->owner->getKey());
});

it('rejects duplicate identities within the same tenant before insert', function (): void {
    OwnerContext::withOwner($this->owner, fn (): Product => Product::factory()->create([
        'slug' => 'tenant-duplicate',
        'sku' => 'TENANT-DUPLICATE',
    ]));

    expect(fn () => OwnerContext::withOwner($this->owner, fn (): Product => Product::factory()->create([
        'slug' => 'tenant-duplicate',
        'sku' => 'TENANT-DUPLICATE',
    ])))->toThrow(InvalidArgumentException::class);

    expect(Product::query()->withoutOwnerScope()->where('slug', 'tenant-duplicate')->count())->toBe(1);
});

it('allows tenant variants to reuse a global sku', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $globalProduct = Product::factory()->create(['sku' => 'GLOBAL-PARENT']);
        $globalProduct->variants()->create(['sku' => 'SHARED-VARIANT-SKU']);
    });

    $tenantVariant = OwnerContext::withOwner($this->owner, function (): Variant {
        $tenantProduct = Product::factory()->create(['sku' => 'TENANT-PARENT']);

        return $tenantProduct->variants()->create(['sku' => 'SHARED-VARIANT-SKU']);
    });

    expect($tenantVariant->owner_type)->toBe($this->owner->getMorphClass())
        ->and((string) $tenantVariant->owner_id)->toBe((string) $this->owner->getKey());
});

it('rejects duplicate variant skus within the same tenant before insert', function (): void {
    $tenantProduct = OwnerContext::withOwner($this->owner, fn (): Product => Product::factory()->create([
        'sku' => 'TENANT-VARIANT-PARENT',
    ]));

    OwnerContext::withOwner($this->owner, fn (): Variant => $tenantProduct->variants()->create(['sku' => 'TENANT-VARIANT-SKU']));

    expect(fn () => OwnerContext::withOwner($this->owner, fn (): Variant => $tenantProduct->variants()->create(['sku' => 'TENANT-VARIANT-SKU'])))
        ->toThrow(InvalidArgumentException::class);

    expect(Variant::query()->withoutOwnerScope()->where('sku', 'TENANT-VARIANT-SKU')->count())->toBe(1);
});
