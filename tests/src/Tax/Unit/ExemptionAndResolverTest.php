<?php

declare(strict_types=1);

use AIArmada\Tax\Actions\Exemption\RequestTaxExemption;
use AIArmada\Tax\Actions\Exemption\UpdateTaxExemptionAction;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;
use AIArmada\Tax\States\TaxExemptionState\ApprovedState;
use AIArmada\Tax\States\TaxExemptionState\PendingState;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

describe('Exemption requests', function (): void {
    it('forces new requests into pending and drops privileged fields', function (): void {
        $zone = TaxZone::query()->create([
            'name' => 'Request Zone',
            'code' => 'REQUEST-ZONE',
            'is_active' => true,
        ]);

        $exemption = app(RequestTaxExemption::class)->execute([
            'exemptable_id' => 'customer-1',
            'exemptable_type' => 'App\\Models\\Customer',
            'tax_zone_id' => $zone->id,
            'reason' => 'Non-profit organization',
            'certificate_number' => 'CERT-1',
            'status' => ApprovedState::class,
            'verified_at' => now()->toDateTimeString(),
            'rejection_reason' => 'forged',
            'owner_type' => 'App\\Models\\Tenant',
            'owner_id' => 'tenant-1',
        ]);

        expect($exemption->status)->toBeInstanceOf(PendingState::class)
            ->and($exemption->verified_at)->toBeNull()
            ->and($exemption->rejection_reason)->toBeNull()
            ->and($exemption->owner_type)->toBeNull()
            ->and($exemption->owner_id)->toBeNull()
            ->and($exemption->reason)->toBe('Non-profit organization')
            ->and($exemption->certificate_number)->toBe('CERT-1');
    });
});

describe('Zone resolver cache', function (): void {
    it('clears the default zone cache along with child resolvers', function (): void {
        $resolver = app(TaxZoneResolverInterface::class);
        $context = [];

        $zone = TaxZone::query()->create([
            'name' => 'Default Zone',
            'code' => 'DEFAULT-ZONE',
            'is_default' => true,
            'is_active' => true,
        ]);

        expect($resolver->resolve(null, $context)?->is($zone))->toBeTrue();

        $zone->delete();

        expect($resolver->resolve(null, $context))->toBeNull();
    });
});

describe('Owner mass assignment', function (): void {
    it('ignores owner fields passed to mass assignment', function (): void {
        $zone = TaxZone::query()->create([
            'name' => 'Spoofed Owner Zone',
            'code' => 'SPOOF-OWNER',
            'owner_type' => 'App\\Models\\Tenant',
            'owner_id' => 'tenant-9',
            'is_active' => true,
        ]);

        expect($zone->owner_type)->toBeNull()
            ->and($zone->owner_id)->toBeNull();

        $exemption = TaxExemption::query()->create([
            'exemptable_id' => 'customer-9',
            'exemptable_type' => 'App\\Models\\Customer',
            'reason' => 'Ownership probe',
            'status' => PendingState::class,
            'owner_type' => 'App\\Models\\Tenant',
            'owner_id' => 'tenant-9',
        ]);

        expect($exemption->owner_type)->toBeNull()
            ->and($exemption->owner_id)->toBeNull();
    });
});

it('does not allow ordinary exemption updates to set privileged lifecycle fields', function (): void {
    $exemption = app(RequestTaxExemption::class)->execute([
        'exemptable_type' => 'App\\Models\\Customer',
        'exemptable_id' => 'customer-1',
        'reason' => 'Original request',
    ]);

    $updated = app(UpdateTaxExemptionAction::class)->execute($exemption->id, [
        'reason' => 'Updated request',
        'status' => ApprovedState::class,
        'verified_at' => now(),
        'rejection_reason' => 'Forged',
    ]);

    expect($updated->fresh()->isPending())->toBeTrue()
        ->and($updated->fresh()->verified_at)->toBeNull()
        ->and($updated->fresh()->rejection_reason)->toBeNull()
        ->and($updated->fresh()->reason)->toBe('Updated request');
});

it('prevents ordinary edits from changing an approved exemption', function (): void {
    $exemption = app(RequestTaxExemption::class)->execute([
        'exemptable_type' => 'App\\Models\\Customer',
        'exemptable_id' => 'customer-1',
        'reason' => 'Original request',
    ]);
    $exemption->approve();

    expect(fn () => app(UpdateTaxExemptionAction::class)->execute($exemption->id, ['reason' => 'Replaced request']))
        ->toThrow(AuthorizationException::class);

    expect($exemption->fresh()->reason)->toBe('Original request')
        ->and($exemption->fresh()->isApproved())->toBeTrue();
});

it('rejects nonexistent tax zones even without owner scoping', function (): void {
    config(['tax.features.owner.enabled' => false]);

    expect(fn () => app(RequestTaxExemption::class)->execute([
        'exemptable_type' => 'App\\Models\\Customer',
        'exemptable_id' => (string) Str::uuid(),
        'tax_zone_id' => (string) Str::uuid(),
        'reason' => 'Invalid zone',
    ]))->toThrow(AuthorizationException::class);
});

it('rejects invalid exemption validity periods on requests and updates', function (): void {
    $attributes = [
        'exemptable_type' => 'App\\Models\\Customer',
        'exemptable_id' => (string) Str::uuid(),
        'reason' => 'Validity test',
        'starts_at' => now()->addDays(2),
    ];

    expect(fn () => app(RequestTaxExemption::class)->execute($attributes + ['expires_at' => now()->addDay()]))
        ->toThrow(ValidationException::class);

    $exemption = app(RequestTaxExemption::class)->execute($attributes);

    expect(fn () => app(UpdateTaxExemptionAction::class)->execute($exemption->id, ['expires_at' => now()->addDay()]))
        ->toThrow(ValidationException::class);

    expect($exemption->fresh()->expires_at)->toBeNull();
});
