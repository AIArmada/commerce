<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Policies\ProductPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->policy = app(ProductPolicy::class);
    $this->user = new class implements Illuminate\Contracts\Auth\Access\Authorizable
    {
        use Authorizable;
    };

    Gate::define('product.view', static fn (): bool => true);
});

it('allows access when owner mode is disabled', function (): void {
    config()->set('products.owner.enabled', false);

    expect($this->policy->view($this->user, new Product))->toBeTrue();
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
    $product = new class extends Product
    {
        public function belongsToOwner(Model $owner): bool
        {
            return false;
        }
    };

    $result = OwnerContext::withOwner($owner, fn () => $this->policy->view($this->user, $product));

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
    $product = new class extends Product
    {
        public function belongsToOwner(Model $owner): bool
        {
            return $owner->getKey() === 'owner-1';
        }
    };

    $result = OwnerContext::withOwner($owner, fn () => $this->policy->view($this->user, $product));

    expect($result)->toBeTrue();
});
