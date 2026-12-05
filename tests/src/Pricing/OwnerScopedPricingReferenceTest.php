<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\Pricing\Queries\OwnerScopedPricingReference;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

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
    config()->set('pricing.owner.enabled', true);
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
    $previous = Relation::morphMap();

    Relation::morphMap(['broken-pricing-reference' => 'Missing\\PricingReferenceModel']);

    try {
        expect(fn () => OwnerScopedPricingReference::assertAccessible(
            'broken-pricing-reference',
            'reference-id',
            null,
            null,
            'Priceable entity',
        ))->toThrow(AuthorizationException::class);

        expect(fn () => OwnerScopedPricingReference::assertAccessible(
            'missing-pricing-reference-alias',
            'reference-id',
            null,
            null,
            'Priceable entity',
        ))->toThrow(AuthorizationException::class);
    } finally {
        Relation::morphMap($previous, false);
    }
});

it('falls back to default owner columns when a HasOwner model has no owner scope config', function (): void {
    expect(fn () => OwnerScopedPricingReference::assertAccessible(
        DefaultColumnPricingReferenceModel::class,
        '11111111-1111-4111-8111-000000000001',
        null,
        null,
        'Priceable entity',
    ))->toThrow(AuthorizationException::class, 'not accessible');
});
