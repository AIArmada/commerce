<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource\Tables\AffiliateConversionsTable;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    Gate::before(fn (?object $user): bool => true);
});

function createHeldConversion(string $code, int $commissionMinor = 5000): AffiliateConversion
{
    $affiliate = Affiliate::create([
        'code' => $code,
        'name' => "Holding Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subtotal_minor' => 50000,
        'value_minor' => 50000,
        'commission_minor' => $commissionMinor,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => now()->subDay(),
    ]);

    app(ApplyConversionAccounting::class)->handle($conversion);

    return $conversion;
}

test('approving a conversion releases its commission from holding', function (): void {
    $conversion = createHeldConversion('HOLD001');

    expect(AffiliateBalance::query()->where('affiliate_id', $conversion->affiliate_id)->where('currency', 'USD')->first()->holding_minor)->toBe(5000);

    expect(AffiliateConversionsTable::updateStatus($conversion, ApprovedConversion::class))->toBeTrue();

    $balance = AffiliateBalance::query()->where('affiliate_id', $conversion->affiliate_id)->where('currency', 'USD')->first()->fresh();

    expect($balance->holding_minor)->toBe(0)
        ->and($balance->available_minor)->toBe(5000)
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();

    expect(AffiliateConversionsTable::updateStatus($conversion->fresh(), ApprovedConversion::class))->toBeTrue();
    $balance->refresh();
    expect($balance->holding_minor)->toBe(0)
        ->and($balance->available_minor)->toBe(5000);
});

test('rejecting a conversion voids its held commission', function (): void {
    $conversion = createHeldConversion('HOLD002');

    expect(AffiliateConversionsTable::updateStatus($conversion, RejectedConversion::class))->toBeTrue();

    $balance = AffiliateBalance::query()->where('affiliate_id', $conversion->affiliate_id)->where('currency', 'USD')->first()->fresh();

    expect($balance->holding_minor)->toBe(0)
        ->and($balance->available_minor)->toBe(0)
        ->and($balance->lifetime_earnings_minor)->toBe(0);
});

test('approving an off-record conversion credits lifetime earnings for the uncovered remainder', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'OFFREC001',
        'name' => 'Off-record test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subtotal_minor' => 50000,
        'value_minor' => 50000,
        'commission_minor' => 5000,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => now()->subDay(),
    ]);

    expect(AffiliateConversionsTable::updateStatus($conversion, ApprovedConversion::class))->toBeTrue();

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->holding_minor)->toBe(0)
        ->and($balance->available_minor)->toBe(5000)
        ->and($balance->lifetime_earnings_minor)->toBe(5000);
});

function createOffRecordPendingHeld(Affiliate $affiliate, int $commissionMinor): AffiliateConversion
{
    return AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'subtotal_minor' => 50000,
        'value_minor' => 50000,
        'commission_minor' => $commissionMinor,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => now()->subDay(),
    ]);
}

test('approving an off-record conversion does not release a neighboring hold', function (): void {
    $held = createHeldConversion('HOLDMIX1');
    $affiliate = Affiliate::query()->findOrFail($held->affiliate_id);
    $offRecord = createOffRecordPendingHeld($affiliate, 3000);

    expect(AffiliateConversionsTable::updateStatus($offRecord, ApprovedConversion::class))->toBeTrue();

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->holding_minor)->toBe(5000)
        ->and($balance->available_minor)->toBe(3000)
        ->and($balance->lifetime_earnings_minor)->toBe(8000);

    expect(AffiliateConversionsTable::updateStatus($held->fresh(), ApprovedConversion::class))->toBeTrue();

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->holding_minor)->toBe(0)
        ->and($balance->available_minor)->toBe(8000)
        ->and($balance->lifetime_earnings_minor)->toBe(8000);
});

test('rejecting an off-record conversion does not void a neighboring hold', function (): void {
    $held = createHeldConversion('HOLDMIX2');
    $affiliate = Affiliate::query()->findOrFail($held->affiliate_id);
    $offRecord = createOffRecordPendingHeld($affiliate, 3000);

    expect(AffiliateConversionsTable::updateStatus($offRecord, RejectedConversion::class))->toBeTrue();

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->holding_minor)->toBe(5000)
        ->and($balance->available_minor)->toBe(0)
        ->and($balance->lifetime_earnings_minor)->toBe(5000);
});

test('reversing an off-record pending conversion does not void a neighboring hold', function (): void {
    $held = createHeldConversion('HOLDMIX3');
    $affiliate = Affiliate::query()->findOrFail($held->affiliate_id);
    $offRecord = createOffRecordPendingHeld($affiliate, 3000);

    app(ReverseAffiliateConversion::class)->handle($offRecord, 'duplicate');

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->holding_minor)->toBe(5000)
        ->and($balance->available_minor)->toBe(0)
        ->and($balance->lifetime_earnings_minor)->toBe(5000);
});

test('approving a held conversion voids stale hold left by a downward adjustment', function (): void {
    $held = createHeldConversion('HOLDMIX4', 5000);
    $affiliate = Affiliate::query()->findOrFail($held->affiliate_id);

    $held->forceFill(['commission_minor' => 3000])->save();

    expect(AffiliateConversionsTable::updateStatus($held->fresh(), ApprovedConversion::class))->toBeTrue();

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->holding_minor)->toBe(0)
        ->and($balance->available_minor)->toBe(3000)
        ->and($balance->lifetime_earnings_minor)->toBe(3000);
});

test('cancelled conversion accounting writes roll back approval and can be retried', function (string $stage): void {
    $conversion = createHeldConversion('HOLD-VETO-' . $stage);
    $balance = AffiliateBalance::query()->where('affiliate_id', $conversion->affiliate_id)->firstOrFail();
    $veto = true;

    AffiliateBalance::updating(static function (AffiliateBalance $candidate) use ($stage, &$veto): bool {
        return ! ($veto && $candidate->isDirty($stage === 'holding' ? 'holding_minor' : 'available_minor') && in_array($stage, ['holding', 'available'], true));
    });
    AffiliateConversion::saving(static function (AffiliateConversion $candidate) use ($stage, &$veto): bool {
        return ! ($veto && match ($stage) {
            'status' => $candidate->isDirty('status'),
            'marker' => $candidate->isDirty('held_minor'),
            default => false,
        });
    });

    $admin = app(ConversionAdministration::class);
    expect(fn (): bool => $admin->transition($conversion->id, ApprovedConversion::value()))
        ->toThrow(LogicException::class, 'cancelled')
        ->and($conversion->fresh()->status->equals(PendingConversion::class))->toBeTrue()
        ->and($conversion->fresh()->held_minor)->toBe(5000)
        ->and($balance->fresh()->holding_minor)->toBe(5000)
        ->and($balance->fresh()->available_minor)->toBe(0)
        ->and($balance->fresh()->lifetime_earnings_minor)->toBe(5000);

    $veto = false;

    expect($admin->transition($conversion->id, ApprovedConversion::value()))->toBeTrue()
        ->and($conversion->fresh()->held_minor)->toBe(0)
        ->and($balance->fresh()->holding_minor)->toBe(0)
        ->and($balance->fresh()->available_minor)->toBe(5000);
})->with(['status', 'holding', 'available', 'marker']);
