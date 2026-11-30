<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Fixtures\TaxGeography;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Contracts\TaxJurisdictionPolicyInterface;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\ResolveAdditiveTaxZones;
use AIArmada\Tax\Services\TaxCalculationMemo;
use AIArmada\Tax\Services\TaxCalculator;
use Illuminate\Validation\ValidationException;

function layeredTaxZone(string $code, int $rate, array $attributes = [], array $rateAttributes = []): TaxZone
{
    $zone = TaxZone::query()->create(array_replace([
        'name' => $code,
        'code' => $code,
        'country_id' => TaxGeography::country('US')->id,
        'state_id' => TaxGeography::state('US', 'CA')->id,
        'jurisdiction_level' => 'state',
        'prices_include_tax' => false,
        'shipping_taxable' => true,
        'priority' => 20,
    ], $attributes));

    TaxRate::query()->create(array_replace(['zone_id' => $zone->id, 'name' => $code, 'rate' => $rate], $rateAttributes));

    return $zone;
}

it('stacks independently confirmed county city and district rates over a state base', function (): void {
    $state = layeredTaxZone('US-TEST-STATE', 500);
    layeredTaxZone('US-TEST-COUNTY', 100, ['is_additive' => true, 'jurisdiction_level' => 'county', 'requires_jurisdiction_confirmation' => true]);
    layeredTaxZone('US-TEST-CITY', 75, ['is_additive' => true, 'jurisdiction_level' => 'city', 'requires_jurisdiction_confirmation' => true]);
    layeredTaxZone('US-TEST-DISTRICT', 25, ['is_additive' => true, 'jurisdiction_level' => 'district', 'requires_jurisdiction_confirmation' => true]);
    $context = ['address' => ['country' => 'US', 'state' => 'CA'], 'currency' => 'USD'];
    $calculator = app(TaxCalculator::class);

    expect(fn () => $calculator->calculateTax(10000, context: $context))->toThrow(InvalidArgumentException::class, 'must be confirmed')
        ->and(fn () => $calculator->calculateTax(10000, context: $context + ['confirmed_tax_zone_codes' => ['UNKNOWN']]))->toThrow(InvalidArgumentException::class)
        ->and($calculator->calculateTax(10000, context: $context + ['confirmed_tax_zone_codes' => []])->taxAmount)->toBe(500);

    $result = $calculator->calculateTax(10000, context: $context + ['confirmed_tax_zone_codes' => ['US-TEST-COUNTY', 'US-TEST-CITY', 'US-TEST-DISTRICT']]);

    expect($result->taxAmount)->toBe(700)
        ->and($result->ratePercentage)->toEqual(700)
        ->and($result->zoneId)->toBe(TaxRate::query()->findOrFail($result->rateId)->zone_id)
        ->and(array_column($result->breakdown, 'zone_code'))->toContain('US-TEST-STATE', 'US-TEST-COUNTY', 'US-TEST-CITY', 'US-TEST-DISTRICT')
        ->and($calculator->calculateTax(10000, zoneId: $state->id, context: $context)->taxAmount)->toBe(500);
});

it('applies exclusive regional replacement plus independently effective additive components', function (): void {
    layeredTaxZone('TEST-NATIONAL', 100, ['state_id' => null, 'priority' => 10]);
    layeredTaxZone('TEST-STATE', 500);
    layeredTaxZone('TEST-LOCAL', 100, ['is_additive' => true, 'shipping_taxable' => false], ['effective_until' => '2027-01-01T00:00:00Z']);
    layeredTaxZone('OTHER-STATE', 900, ['state_id' => TaxGeography::state('US', 'TX')->id]);
    $context = ['address' => ['country' => 'US', 'state' => 'TX'], 'tax_address' => ['country' => 'US', 'state' => 'CA'], '_tax_memo' => new TaxCalculationMemo];
    $calculator = app(TaxCalculator::class);

    expect($calculator->calculateTax(10000, context: $context + ['calculated_at' => new DateTimeImmutable('2026-12-31T23:59:59Z')])->taxAmount)->toBe(600)
        ->and($calculator->calculateTax(10000, context: $context + ['calculated_at' => new DateTimeImmutable('2027-01-01T00:00:00Z')])->taxAmount)->toBe(500)
        ->and($calculator->calculateShippingTax(10000, context: $context + ['calculated_at' => new DateTimeImmutable('2026-12-31T23:59:59Z')])->taxAmount)->toBe(500);
});

it('uses a common inclusive net base for layered rates and rejects conflicting price flags', function (): void {
    layeredTaxZone('TEST-BASE', 500, ['prices_include_tax' => true]);
    $local = layeredTaxZone('TEST-ADD', 100, ['is_additive' => true, 'prices_include_tax' => true]);
    $calculator = app(TaxCalculator::class);
    $context = ['address' => ['country' => 'US', 'state' => 'CA']];

    expect($calculator->calculateTax(10600, context: $context)->taxAmount)->toBe(600);

    $local->update(['prices_include_tax' => false]);

    expect(fn () => $calculator->calculateTax(10600, context: $context))->toThrow(InvalidArgumentException::class, 'agree on tax-inclusive pricing');
});

it('applies zone-specific exemptions without waiving the other tax layers', function (): void {
    $state = layeredTaxZone('TEST-BASE', 500);
    $local = layeredTaxZone('TEST-ADD', 100, ['is_additive' => true]);
    $user = User::factory()->create();
    TaxExemption::query()->create(['exemptable_id' => $user->getKey(), 'exemptable_type' => $user->getMorphClass(), 'tax_zone_id' => $state->id, 'reason' => 'State exemption', 'status' => 'approved']);
    $context = ['address' => ['country' => 'US', 'state' => 'CA'], 'exemptable' => $user];

    $result = app(TaxCalculator::class)->calculateTax(10000, context: $context);

    expect($result->taxAmount)->toBe(100)
        ->and($result->isExempt())->toBeFalse()
        ->and($result->breakdown[0]['zone_id'])->toBe($local->id);
});

it('does not expose sibling jurisdiction rates and avoids duplicate global layers', function (): void {
    config(['tax.features.owner.enabled' => true, 'tax.features.owner.include_global' => true]);
    $owner = User::factory()->create();
    $other = User::factory()->create();

    OwnerContext::withOwner(null, function (): void {
        layeredTaxZone('TEST-BASE', 500);
        layeredTaxZone('TEST-ADD', 100, ['is_additive' => true]);
    });
    OwnerContext::withOwner($other, fn () => layeredTaxZone('SIBLING-ADD', 900, ['is_additive' => true]));

    OwnerContext::withOwner($owner, function (): void {
        layeredTaxZone('TEST-ADD', 200, ['is_additive' => true]);
        $result = app(TaxCalculator::class)->calculateTax(10000, context: ['address' => ['country' => 'US', 'state' => 'CA']]);

        expect($result->taxAmount)->toBe(700)
            ->and(array_column($result->breakdown, 'zone_code'))->not->toContain('SIBLING-ADD');
    });
});

it('rejects unconfirmed local configuration and foreign policy zone IDs', function (): void {
    expect(fn () => layeredTaxZone('BAD-LOCAL', 100, ['is_additive' => true, 'jurisdiction_level' => 'city']))->toThrow(ValidationException::class);
    layeredTaxZone('TEST-BASE', 500);
    app()->instance(TaxJurisdictionPolicyInterface::class, new class implements TaxJurisdictionPolicyInterface
    {
        public function select(array $candidates, string $taxClass, array $context): array
        {
            return ['unmatched-id'];
        }
    });

    expect(fn () => app(TaxCalculator::class)->calculateTax(10000, context: ['address' => ['country' => 'US', 'state' => 'CA']]))->toThrow(InvalidArgumentException::class, 'inaccessible or unmatched');
});

it('reports the actually selected additive zone when the policy excludes the base', function (): void {
    layeredTaxZone('AUDIT-BASE', 500);
    $local = layeredTaxZone('AUDIT-LOCAL', 100, ['is_additive' => true]);
    app()->instance(TaxJurisdictionPolicyInterface::class, new class implements TaxJurisdictionPolicyInterface
    {
        public function select(array $candidates, string $taxClass, array $context): array
        {
            return [$candidates[1]->id];
        }
    });

    $result = app(TaxCalculator::class)->calculateTax(10000, context: ['address' => ['country' => 'US', 'state' => 'CA']]);

    expect($result->taxAmount)->toBe(100)
        ->and($result->zoneId)->toBe($local->id)
        ->and($result->zoneName)->toBe($local->name);
});

it('uses the explicit calculation owner when verifying a matching base jurisdiction', function (): void {
    config(['tax.features.owner.enabled' => true, 'tax.features.owner.include_global' => false]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $base = OwnerContext::withOwner($owner, fn () => layeredTaxZone('AUDIT-BASE', 500));
    $local = OwnerContext::withOwner($owner, fn () => layeredTaxZone('AUDIT-LOCAL', 100, ['is_additive' => true]));
    $foreign = OwnerContext::withOwner($other, fn () => layeredTaxZone('AUDIT-FOREIGN', 900));
    $context = ['owner' => $owner, 'address' => ['country' => 'US', 'state' => 'CA']];

    OwnerContext::withOwner(null, function () use ($base, $local, $foreign, $context): void {
        $query = app(ResolveAdditiveTaxZones::class);
        expect(array_map(static fn (TaxZone $zone): string => $zone->id, $query->execute($base, null, $context)))->toBe([$local->id])
            ->and(fn () => $query->execute($foreign, null, $context))->toThrow(InvalidArgumentException::class);
    });
});
