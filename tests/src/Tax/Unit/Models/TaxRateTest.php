<?php

declare(strict_types=1);

use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use OwenIt\Auditing\Contracts\Auditable;

describe('TaxRate', function (): void {
    it('can create tax rate', function (): void {
        $zone = TaxZone::create([
            'name' => 'Test Zone',
            'code' => 'TEST',
            'is_active' => true,
        ]);

        $rate = TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Standard Rate',
            'rate' => 600, // 6.00%
            'tax_class' => 'standard',
            'priority' => 10,
            'is_compound' => false,
            'is_active' => true,
        ]);

        $this->assertInstanceOf(TaxRate::class, $rate);
        $this->assertEquals('Standard Rate', $rate->name);
        $this->assertEquals(600, $rate->rate);
        $this->assertEquals('standard', $rate->tax_class);
        $this->assertTrue($rate->is_active);
    });

    it('rejects invalid rates before they are persisted', function (): void {
        $zone = TaxZone::factory()->create();

        foreach ([-1, 10001, 12.55, 'invalid'] as $rate) {
            expect(fn () => TaxRate::create([
                'zone_id' => $zone->id,
                'name' => 'Invalid rate',
                'rate' => $rate,
            ]))->toThrow(InvalidArgumentException::class);
        }

        expect(TaxRate::query()->count())->toBe(0);
    });

    it('rejects missing zones when owner scoping is disabled', function (): void {
        config(['tax.features.owner.enabled' => false]);

        expect(fn () => TaxRate::create([
            'zone_id' => (string) Str::uuid(),
            'name' => 'Orphaned rate',
            'rate' => 600,
        ]))->toThrow(AuthorizationException::class);
    });

    it('active scope', function (): void {
        $zone = TaxZone::create(['name' => 'Zone', 'code' => 'Z', 'is_active' => true]);

        TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Active Rate',
            'rate' => 1000,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Inactive Rate',
            'rate' => 500,
            'tax_class' => 'standard',
            'is_active' => false,
        ]);

        $activeRates = TaxRate::active()->get();

        $this->assertCount(1, $activeRates);
        $this->assertEquals('Active Rate', $activeRates->first()->name);
    });

    it('for class scope', function (): void {
        $zone = TaxZone::create(['name' => 'Zone', 'code' => 'Z', 'is_active' => true]);

        TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Standard Rate',
            'rate' => 600,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Reduced Rate',
            'rate' => 300,
            'tax_class' => 'reduced',
            'is_active' => true,
        ]);

        $standardRates = TaxRate::forClass('standard')->get();

        $this->assertCount(1, $standardRates);
        $this->assertEquals('Standard Rate', $standardRates->first()->name);
    });

    it('for zone scope', function (): void {
        $zone1 = TaxZone::create(['name' => 'Zone 1', 'code' => 'Z1', 'is_active' => true]);
        $zone2 = TaxZone::create(['name' => 'Zone 2', 'code' => 'Z2', 'is_active' => true]);

        TaxRate::create([
            'zone_id' => $zone1->id,
            'name' => 'Rate 1',
            'rate' => 600,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        TaxRate::create([
            'zone_id' => $zone2->id,
            'name' => 'Rate 2',
            'rate' => 800,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        $zone1Rates = TaxRate::forZone($zone1->id)->get();

        $this->assertCount(1, $zone1Rates);
        $this->assertEquals('Rate 1', $zone1Rates->first()->name);
    });

    it('relationship with zone', function (): void {
        $zone = TaxZone::create([
            'name' => 'Test Zone',
            'code' => 'TEST',
            'is_active' => true,
        ]);

        $rate = TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Test Rate',
            'rate' => 1000,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        $this->assertInstanceOf(TaxZone::class, $rate->zone);
        $this->assertEquals($zone->id, $rate->zone->id);
    });

    it('get rate percentage', function (): void {
        $rate = new TaxRate(['rate' => 600]); // 6.00%

        $this->assertEquals(6.0, $rate->getRatePercentage());
    });

    it('get rate decimal', function (): void {
        $rate = new TaxRate(['rate' => 600]); // 6.00%

        $this->assertEquals(0.06, $rate->getRateDecimal());
    });

    it('calculate tax', function (): void {
        $rate = new TaxRate(['rate' => 1000]); // 10.00%

        $tax = $rate->calculateTax(10000); // $100.00

        $this->assertEquals(1000, $tax); // $10.00 in cents
    });

    it('extract tax', function (): void {
        $rate = new TaxRate(['rate' => 1000]); // 10.00%

        $tax = $rate->extractTax(11000); // $110.00 inclusive

        $this->assertEquals(1000, $tax); // $10.00 in cents
    });

    it('get formatted rate', function (): void {
        $rate = new TaxRate(['rate' => 875]); // 8.75%

        $this->assertEquals('8.75%', $rate->getFormattedRate());
    });

    it('casts', function (): void {
        $zone = TaxZone::create(['name' => 'Zone', 'code' => 'Z', 'is_active' => true]);

        $rate = TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Cast Test',
            'rate' => 600,
            'priority' => 5,
            'is_compound' => true,
            'is_active' => false,
        ]);

        $this->assertIsInt($rate->rate);
        $this->assertIsInt($rate->priority);
        $this->assertIsBool($rate->is_compound);
        $this->assertIsBool($rate->is_active);
    });

    it('attributes defaults', function (): void {
        $zone = TaxZone::create(['name' => 'Zone', 'code' => 'Z', 'is_active' => true]);

        $rate = new TaxRate(['zone_id' => $zone->id, 'name' => 'Test']);

        $this->assertEquals('standard', $rate->tax_class);
        $this->assertEquals(0, $rate->priority);
        $this->assertFalse($rate->is_compound);
        $this->assertTrue($rate->is_active);
    });

    it('activity logging', function (): void {
        $zone = TaxZone::create(['name' => 'Zone', 'code' => 'Z', 'is_active' => true]);

        $rate = TaxRate::create([
            'zone_id' => $zone->id,
            'name' => 'Activity Test',
            'rate' => 600,
            'tax_class' => 'standard',
            'is_active' => true,
        ]);

        $rate->update(['rate' => 800]);

        // No audits table in the test DB, so assert the audit contract holds and updates persist.
        $this->assertInstanceOf(Auditable::class, $rate);
        $this->assertEquals(800, $rate->refresh()->rate);
    });
});

it('does not silently convert an unset rate into zero', function (): void {
    $rate = new TaxRate;

    expect($rate->rate)->toBeNull()
        ->and(fn () => $rate->getRateDecimal())->toThrow(LogicException::class);

    $rate->rate = 0;

    expect($rate->rate)->toBe(0)
        ->and($rate->requiredRate())->toBe(0);
});

it('clears optional effective windows for null and blank inputs', function (): void {
    $zone = TaxZone::create(['name' => 'Scheduled', 'code' => 'SCHEDULED']);
    $rate = TaxRate::create([
        'zone_id' => $zone->id,
        'name' => 'Scheduled rate',
        'rate' => 600,
        'effective_from' => '2026-01-01T00:00:00Z',
        'effective_until' => '2027-01-01T00:00:00Z',
    ]);

    $rate->update(['effective_from' => '', 'effective_until' => " \t "]);

    expect($rate->refresh()->effective_from)->toBeNull()
        ->and($rate->effective_until)->toBeNull()
        ->and($rate->getRawOriginal('effective_from'))->toBeNull()
        ->and($rate->getRawOriginal('effective_until'))->toBeNull()
        ->and($rate->getEffectiveFromAttribute(''))->toBeNull()
        ->and($rate->getEffectiveUntilAttribute('  '))->toBeNull()
        ->and(TaxRate::query()->effectiveAt(new DateTimeImmutable('2030-01-01T00:00:00Z'))->whereKey($rate->id)->exists())->toBeTrue();
});

it('qualifies effective window columns when joining another rate table', function (): void {
    $zone = TaxZone::create(['name' => 'Scheduled', 'code' => 'SCHEDULED']);
    $rate = TaxRate::create(['zone_id' => $zone->id, 'name' => 'Rate', 'rate' => 600]);
    $table = $rate->getTable();

    $count = TaxRate::query()
        ->join($table . ' as other_rates', $table . '.id', '=', 'other_rates.id')
        ->effectiveAt(new DateTimeImmutable('2026-01-01T00:00:00Z'))
        ->whereKey($rate->id)
        ->count();

    expect($count)->toBe(1);
});
