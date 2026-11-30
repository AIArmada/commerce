<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Actions\InstallCountryTaxAction;
use AIArmada\Tax\Actions\ScheduleCountryTaxRateAction;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\TaxCalculator;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    CarbonImmutable::setTestNow(new CarbonImmutable('2026-11-30T00:00:00Z'));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function unscheduleThaiRate(): TaxRate
{
    app(InstallCountryTaxAction::class)->execute('TH');
    $zone = TaxZone::query()->where('code', 'TH')->firstOrFail();

    TaxRate::query()->where('zone_id', $zone->id)->where('tax_class', 'standard')->where('rate', 1000)->firstOrFail()->delete();
    $rate = TaxRate::query()->where('zone_id', $zone->id)->where('tax_class', 'standard')->where('rate', 700)->firstOrFail();
    $rate->update(['effective_until' => null]);

    return $rate;
}

it('schedules the final preset transition without altering historical amounts', function (): void {
    $old = unscheduleThaiRate();
    $action = app(ScheduleCountryTaxRateAction::class);
    $boundary = new DateTimeImmutable('2027-09-30T17:00:00Z');
    $id = $action->execute('TH', 'TH', 'standard', $old->id, 700, 1000, $boundary);
    $new = TaxRate::query()->findOrFail($id);

    expect($old->refresh()->requiredRate())->toBe(700)
        ->and($old->effective_until?->equalTo($boundary))->toBeTrue()
        ->and($new->requiredRate())->toBe(1000)
        ->and($new->effective_from?->equalTo($boundary))->toBeTrue()
        ->and($new->effective_until)->toBeNull();

    $calculator = app(TaxCalculator::class);

    expect($calculator->calculateTax(10000, 'standard', $old->zone_id, [
        'prices_include_tax' => false,
        'calculated_at' => $boundary->modify('-1 second'),
    ])->taxAmount)->toBe(700)
        ->and($calculator->calculateTax(10000, 'standard', $old->zone_id, [
            'prices_include_tax' => false,
            'calculated_at' => $boundary,
        ])->taxAmount)->toBe(1000)
        ->and(fn () => $action->execute('TH', 'TH', 'standard', $old->id, 700, 1000, $boundary))->toThrow(InvalidArgumentException::class);
});

it('rejects customized rates and conflicting schedules without mutation', function (): void {
    $old = unscheduleThaiRate();
    $action = app(ScheduleCountryTaxRateAction::class);
    $boundary = new DateTimeImmutable('2027-09-30T17:00:00Z');
    $old->update(['rate' => 650]);

    expect(fn () => $action->execute('TH', 'TH', 'standard', $old->id, 700, 1000, $boundary))->toThrow(InvalidArgumentException::class)
        ->and($old->refresh()->effective_until)->toBeNull();

    $old->update(['rate' => 700]);
    TaxRate::query()->create([
        'zone_id' => $old->zone_id,
        'name' => 'Conflicting rate',
        'rate' => 200,
        'effective_from' => $boundary,
    ]);

    expect(fn () => $action->execute('TH', 'TH', 'standard', $old->id, 700, 1000, $boundary))->toThrow(InvalidArgumentException::class)
        ->and($old->refresh()->effective_until)->toBeNull();
});

it('rejects historical transitions and requires explicit CLI confirmation', function (): void {
    $old = unscheduleThaiRate();

    $this->artisan('tax:schedule-country-rate', [
        'country' => 'TH',
        'zone' => 'TH',
        'class' => 'standard',
        'rate-id' => $old->id,
        'expected-rate' => '700',
        'expected-new-rate' => '1000',
        'effective-from' => '2027-09-30T17:00:00Z',
    ])->assertFailed();

    expect($old->refresh()->effective_until)->toBeNull();

    CarbonImmutable::setTestNow(new CarbonImmutable('2027-10-01T00:00:00Z'));

    expect(fn () => app(ScheduleCountryTaxRateAction::class)->execute('TH', 'TH', 'standard', $old->id, 700, 1000, new DateTimeImmutable('2027-09-30T17:00:00Z')))->toThrow(InvalidArgumentException::class)
        ->and($old->refresh()->effective_until)->toBeNull();
});

it('does not schedule global or sibling owner rates in an owned scope', function (): void {
    config(['tax.features.owner.enabled' => true, 'tax.features.owner.include_global' => true]);
    $owner = User::factory()->create();
    $globalRate = OwnerContext::withOwner(null, fn () => unscheduleThaiRate());

    OwnerContext::withOwner($owner, function () use ($globalRate): void {
        expect(fn () => app(ScheduleCountryTaxRateAction::class)->execute('TH', 'TH', 'standard', $globalRate->id, 700, 1000, new DateTimeImmutable('2027-09-30T17:00:00Z')))->toThrow(InvalidArgumentException::class);
    });

    OwnerContext::withOwner(null, fn () => expect($globalRate->refresh()->effective_until)->toBeNull());
});

it('requires the reviewed successor amount and rolls back a cancelled creation', function (): void {
    $old = unscheduleThaiRate();
    $action = app(ScheduleCountryTaxRateAction::class);
    $boundary = new DateTimeImmutable('2027-09-30T17:00:00Z');

    expect(fn () => $action->execute('TH', 'TH', 'standard', $old->id, 700, 900, $boundary))->toThrow(InvalidArgumentException::class)
        ->and($old->refresh()->effective_until)->toBeNull();

    TaxRate::creating(fn (): bool => false);

    expect(fn () => $action->execute('TH', 'TH', 'standard', $old->id, 700, 1000, $boundary))->toThrow(RuntimeException::class, 'Creating the scheduled rate was cancelled.')
        ->and($old->refresh()->effective_until)->toBeNull()
        ->and(TaxRate::query()->where('zone_id', $old->zone_id)->where('tax_class', 'standard')->count())->toBe(1);
});

it('schedules a confirmed rate transition through Artisan', function (): void {
    $old = unscheduleThaiRate();

    $this->artisan('tax:schedule-country-rate', [
        'country' => 'TH',
        'zone' => 'TH',
        'class' => 'standard',
        'rate-id' => $old->id,
        'expected-rate' => '700',
        'expected-new-rate' => '1000',
        'effective-from' => '2027-09-30T17:00:00Z',
        '--confirm' => true,
    ])->assertSuccessful();

    expect($old->refresh()->effective_until?->toIso8601String())->toBe('2027-09-30T17:00:00+00:00')
        ->and(TaxRate::query()->where('zone_id', $old->zone_id)->where('tax_class', 'standard')->where('rate', 1000)->exists())->toBeTrue();
});

it('schedules existing owned records when owner scoping is disabled', function (): void {
    config(['tax.features.owner.enabled' => true]);
    $owner = User::factory()->create();
    $old = OwnerContext::withOwner($owner, fn () => unscheduleThaiRate());
    config(['tax.features.owner.enabled' => false]);

    $id = app(ScheduleCountryTaxRateAction::class)->execute('TH', 'TH', 'standard', $old->id, 700, 1000, new DateTimeImmutable('2027-09-30T17:00:00Z'));

    expect(TaxRate::query()->findOrFail($id)->zone_id)->toBe($old->zone_id)
        ->and($old->refresh()->effective_until?->toIso8601String())->toBe('2027-09-30T17:00:00+00:00');
});

it('returns a clean command failure when persistence is cancelled or owner options are empty', function (): void {
    $old = unscheduleThaiRate();
    $arguments = [
        'country' => 'TH',
        'zone' => 'TH',
        'class' => 'standard',
        'rate-id' => $old->id,
        'expected-rate' => '700',
        'expected-new-rate' => '1000',
        'effective-from' => '2027-09-30T17:00:00Z',
        '--confirm' => true,
    ];

    $this->artisan('tax:schedule-country-rate', $arguments + ['--owner-type' => '', '--owner-id' => ''])->assertFailed();

    TaxRate::creating(fn (): bool => false);

    $this->artisan('tax:schedule-country-rate', $arguments)->assertFailed();
    expect($old->refresh()->effective_until)->toBeNull();
});
