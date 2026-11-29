<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\Pricing\Queries\OwnerScopedPricingReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

abstract class AbstractPricingReferenceModel extends Model
{
    protected $table = 'prices';
}

class DefaultColumnPricingReferenceModel extends Model
{
    use HasOwner;

    protected $table = 'prices';
}

beforeEach(function (): void {
    config()->set('pricing.features.owner.enabled', true);
});

it('rejects references to classes that are not Eloquent models', function (): void {
    expect(fn () => OwnerScopedPricingReference::assertAccessible(
        stdClass::class,
        'reference-id',
        null,
        null,
        'Priceable entity',
    ))->toThrow(AuthorizationException::class);

    expect(fn () => OwnerScopedPricingReference::assertAccessible(
        'string-value',
        'reference-id',
        null,
        null,
        'Priceable entity',
    ))->toThrow(AuthorizationException::class);
});

it('rejects references to abstract models', function (): void {
    expect(fn () => OwnerScopedPricingReference::assertAccessible(
        AbstractPricingReferenceModel::class,
        'reference-id',
        null,
        null,
        'Priceable entity',
    ))->toThrow(AuthorizationException::class);
});

it('rejects unresolved morph aliases', function (): void {
    expect(fn () => OwnerScopedPricingReference::assertAccessible(
        'missing-pricing-reference-alias',
        'reference-id',
        null,
        null,
        'Priceable entity',
    ))->toThrow(AuthorizationException::class);
});

it('falls back to default owner columns when a HasOwner model has no owner scope config', function (): void {
    expect(fn () => OwnerScopedPricingReference::assertAccessible(
        DefaultColumnPricingReferenceModel::class,
        'missing-reference',
        null,
        null,
        'Priceable entity',
    ))->toThrow(AuthorizationException::class, 'not accessible');
});
