<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Policies\ProductPolicy;
use Illuminate\Database\Eloquent\Model;

beforeEach(function (): void {
    $this->policy = app(ProductPolicy::class);
});

it('allows access when owner mode is disabled', function (): void {
    config()->set('products.owner.enabled', false);

    expect($this->policy->view(null, new Product))->toBeTrue();
});

it('denies access when owner is set but product belongs to different owner', function (): void {
    config()->set('products.owner.enabled', true);
    config()->set('products.owner.include_global', false);

    $owner = new class extends Model
    {
        public $timestamps = false;

        public function getKey(): mixed
        {
            return 'owner-1';
        }
    };
    $otherOwner = new class extends Model
    {
        public $timestamps = false;

        public function getKey(): mixed
        {
            return 'owner-2';
        }
    };
    $product = new Product;
    $product->assignOwner($otherOwner);

    $result = OwnerContext::withOwner($owner, fn () => $this->policy->view(null, $product));

    expect($result)->toBeFalse();
});

it('allows access when product belongs to current owner', function (): void {
    config()->set('products.owner.enabled', true);

    $owner = new class extends Model
    {
        public $timestamps = false;

        public function getKey(): mixed
        {
            return 'owner-1';
        }
    };
    $product = new Product;
    $product->assignOwner($owner);

    $result = OwnerContext::withOwner($owner, fn () => $this->policy->view(null, $product));

    expect($result)->toBeTrue();
});
