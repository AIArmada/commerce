<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Actions\ClaimScheduledPayout;
use AIArmada\Affiliates\Features\Payouts\Actions\UpdatePayoutStatus;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAllocationEvidence;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutEvent;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function f05CreateAffiliate(string $code, int $availableMinor, string $currency = 'USD'): array
{
    $affiliate = Affiliate::query()->create([
        'code' => $code . '-' . Str::lower(Str::random(6)),
        'name' => 'F05 Allocation Affiliate',
        'contact_email' => Str::lower(Str::random(8)) . '@example.test',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => $currency,
    ]);

    $balance = AffiliateBalance::query()->create([
        'affiliate_id' => $affiliate->id,
        'available_minor' => $availableMinor,
        'minimum_payout_minor' => 5_000,
        'currency' => $currency,
    ]);

    return [$affiliate, $balance];
}

function f05InsertConversions(Affiliate $affiliate, array $specs, CarbonImmutable $base): void
{
    $table = (new AffiliateConversion)->getTable();
    $now = CarbonImmutable::now()->toDateTimeString();
    $rows = [];

    foreach ($specs as $i => $spec) {
        $rows[] = [
            'id' => (string) Str::uuid(),
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'payer_reference' => 'test-payer',
            'external_reference' => 'F05-' . Str::random(8) . '-' . $i,
            'value_minor' => 50_000,
            'commission_minor' => $spec[0],
            'commission_currency' => $spec[1],
            // Raw inserts bypass the Spatie state cast, so store the
            // persisted value ('approved'), not the state class name.
            'status' => ApprovedConversion::value(),
            'occurred_at' => $base->addSeconds($i)->toDateTimeString(),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table($table)->insert($chunk);
    }
}

test('allocation skips other currencies and zero commissions before the payable prefix', function (): void {
    [$affiliate, $balance] = f05CreateAffiliate('F05SKIP', 10_000);
    $base = CarbonImmutable::now()->subDays(60);

    $specs = [];
    for ($i = 0; $i < 1_500; $i++) {
        $specs[] = [100, 'EUR'];
    }
    for ($i = 0; $i < 500; $i++) {
        $specs[] = [0, 'USD'];
    }
    $specs[] = [3_000, 'USD'];
    $specs[] = [3_000, 'USD'];

    f05InsertConversions($affiliate, $specs, $base);

    $operation = app(ClaimScheduledPayout::class)->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD');

    expect($operation?->amount_minor)->toBe(6_000)
        ->and($operation?->payout?->conversion_count)->toBe(2)
        ->and($balance->refresh()->available_minor)->toBe(4_000)
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->id)->whereNotNull('affiliate_payout_id')->count())->toBe(2);
});

test('allocation stops at the first unfundable conversion and excludes later cheap rows', function (): void {
    [$affiliate, $balance] = f05CreateAffiliate('F05STOP', 10_000);
    $base = CarbonImmutable::now()->subDays(60);

    f05InsertConversions($affiliate, [
        [7_000, 'USD'],
        [5_000, 'USD'],
        [1_000, 'USD'],
    ], $base);

    $operation = app(ClaimScheduledPayout::class)->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD');

    $linked = AffiliateConversion::query()
        ->where('affiliate_id', $affiliate->id)
        ->whereNotNull('affiliate_payout_id')
        ->orderBy('occurred_at')
        ->pluck('commission_minor')
        ->all();

    expect($operation?->amount_minor)->toBe(7_000)
        ->and($linked)->toBe([7_000])
        ->and($balance->refresh()->available_minor)->toBe(3_000);
});

test('allocation normalizes commission currency case', function (): void {
    [$affiliate, $balance] = f05CreateAffiliate('F05CASE', 10_000);
    $base = CarbonImmutable::now()->subDays(60);

    f05InsertConversions($affiliate, [
        [6_000, 'usd'],
    ], $base);

    $claim = app(ClaimScheduledPayout::class);
    expect($claim->isEligibleSnapshot((string) $affiliate->id, 5_000, 'test-payer', 'USD'))->toBeTrue();

    $operation = $claim->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD');

    expect($operation?->amount_minor)->toBe(6_000)
        ->and($balance->refresh()->available_minor)->toBe(4_000)
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->id)->where('affiliate_payout_id', $operation?->affiliate_payout_id)->count())->toBe(1);
});

test('allocation hydrates at most one batch when the prefix breaks early', function (): void {
    [$affiliate] = f05CreateAffiliate('F05BOUND', 5_000);
    $base = CarbonImmutable::now()->subDays(60);

    $specs = [[3_000, 'USD'], [3_000, 'USD']];
    for ($i = 0; $i < 5_000; $i++) {
        $specs[] = [100, 'USD'];
    }

    f05InsertConversions($affiliate, $specs, $base);

    $hydrated = 0;
    $counting = true;
    AffiliateConversion::retrieved(function () use (&$hydrated, &$counting): void {
        if ($counting) {
            $hydrated++;
        }
    });

    try {
        $operation = app(ClaimScheduledPayout::class)->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD');
    } finally {
        $counting = false;
    }

    expect($operation)->toBeNull()
        ->and($hydrated)->toBeLessThanOrEqual(1_000);
});

test('allocation pages large scans in fixed-size batches', function (): void {
    [$affiliate] = f05CreateAffiliate('F05PAGE', 100_000);
    $base = CarbonImmutable::now()->subDays(60);

    $specs = [];
    for ($i = 0; $i < 2_100; $i++) {
        $specs[] = [10, 'USD'];
    }

    f05InsertConversions($affiliate, $specs, $base);

    $table = (new AffiliateConversion)->getTable();
    $conversionSelects = [];
    $listening = true;
    DB::listen(function (QueryExecuted $query) use (&$conversionSelects, &$listening, $table): void {
        if (! $listening) {
            return;
        }

        if (str_contains($query->sql, "\"{$table}\"") && str_contains($query->sql, 'select')) {
            $conversionSelects[] = $query->sql;
        }
    });

    try {
        app(ClaimScheduledPayout::class)->isEligibleSnapshot((string) $affiliate->id, 5_000, 'test-payer', 'USD');
    } finally {
        $listening = false;
    }

    $paged = array_filter($conversionSelects, static fn (string $sql): bool => str_contains($sql, 'limit'));

    expect($paged)->toHaveCount(3);
});

test('direct scheduled claims reject paused and deactivated affiliates without reserving funds', function (): void {
    foreach (['paused_at', 'deactivated_at'] as $column) {
        [$affiliate, $balance] = f05CreateAffiliate('F05INELIGIBLE', 10_000);
        f05InsertConversions($affiliate, [[6_000, 'USD']], CarbonImmutable::now()->subDays(60));
        $affiliate->forceFill([$column => CarbonImmutable::now()])->save();

        $claim = app(ClaimScheduledPayout::class);

        expect($claim->isEligibleSnapshot((string) $affiliate->id, 5_000, 'test-payer', 'USD'))->toBeFalse()
            ->and($claim->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD'))->toBeNull()
            ->and($balance->refresh()->available_minor)->toBe(10_000)
            ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->id)->whereNotNull('affiliate_payout_id')->count())->toBe(0);
    }
});

test('cancelled scheduled payout writes roll back the claim and permit an exact retry', function (string $stage): void {
    [$affiliate, $balance] = f05CreateAffiliate('F05CANCEL', 10_000);
    f05InsertConversions($affiliate, [[6_000, 'USD']], CarbonImmutable::now()->subDays(60));
    $cancel = true;

    AffiliatePayoutOperation::saving(static function (AffiliatePayoutOperation $operation) use (&$cancel, $stage): ?bool {
        if ($cancel && (($stage === 'claim' && $operation->status === 'claimed') || ($stage === 'reservation' && $operation->status === 'reserved'))) {
            return false;
        }

        return null;
    });
    AffiliatePayout::creating(static function () use (&$cancel, $stage): ?bool {
        return $cancel && $stage === 'payout' ? false : null;
    });
    AffiliatePayoutEvent::creating(static function () use (&$cancel, $stage): ?bool {
        return $cancel && $stage === 'event' ? false : null;
    });

    $claim = app(ClaimScheduledPayout::class);
    expect(fn () => $claim->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD'))->toThrow(LogicException::class)
        ->and($balance->refresh()->available_minor)->toBe(10_000)
        ->and($balance->payout_sequence)->toBe(0)
        ->and(AffiliatePayoutOperation::query()->where('affiliate_id', $affiliate->id)->count())->toBe(0)
        ->and(AffiliatePayout::query()->where('payee_id', $affiliate->id)->count())->toBe(0)
        ->and(AffiliateConversion::query()->where('affiliate_id', $affiliate->id)->whereNotNull('affiliate_payout_id')->count())->toBe(0);

    $cancel = false;
    $operation = $claim->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD');

    expect($operation?->status)->toBe('reserved')
        ->and($operation?->amount_minor)->toBe(6_000)
        ->and($balance->refresh()->available_minor)->toBe(4_000)
        ->and($balance->payout_sequence)->toBe(1);
})->with(['claim', 'payout', 'event', 'reservation']);

test('released allocations remain provable at their original historical cutoff after reallocation', function (string $terminalStatus): void {
    $start = CarbonImmutable::now()->startOfSecond();
    CarbonImmutable::setTestNow($start);

    try {
        [$affiliate, $balance] = f05CreateAffiliate('F05HISTORY', 10_000);
        f05InsertConversions($affiliate, [[6_000, 'USD'], [1_000, 'USD']], $start->subDays(60));
        $claim = app(ClaimScheduledPayout::class);
        $evidence = app(PayoutAllocationEvidence::class);
        $first = $claim->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD');
        $firstPayout = $first->payout;
        $conversion = AffiliateConversion::query()->where('affiliate_payout_id', $firstPayout->id)->orderBy('occurred_at')->firstOrFail();
        $before = $start->addSecond();

        expect($evidence->forConversion((string) $conversion->id, $before)['allocated_minor'])->toBe(6_000)
            ->and(fn () => $conversion->fresh()->update(['affiliate_payout_id' => null]))->toThrow(LogicException::class, 'released by payout settlement')
            ->and(fn () => $conversion->fresh()->delete())->toThrow(LogicException::class, 'allocation evidence cannot be deleted');

        CarbonImmutable::setTestNow($start->addSeconds(2));
        app(UpdatePayoutStatus::class)->handle($firstPayout, $terminalStatus);

        expect($conversion->refresh()->affiliate_payout_id)->toBeNull()
            ->and($conversion->released_payout_ids)->toBe([(string) $firstPayout->id])
            ->and($balance->refresh()->available_minor)->toBe(10_000)
            ->and(fn () => $conversion->fresh()->update(['commission_minor' => 1]))->toThrow(LogicException::class, 'financial terms are immutable')
            ->and(fn () => $conversion->fresh()->delete())->toThrow(LogicException::class, 'allocation evidence cannot be deleted');

        CarbonImmutable::setTestNow($start->addSeconds(4));
        $second = $claim->handle((string) $affiliate->id, 5_000, 'test-payer', 'USD');

        expect($second->affiliate_payout_id)->not->toBe($firstPayout->id)
            ->and($evidence->forConversion((string) $conversion->id, $before)['payout_id'])->toBe((string) $firstPayout->id)
            ->and($evidence->forConversion((string) $conversion->id, $before)['allocated_minor'])->toBe(6_000)
            ->and($evidence->forConversion((string) $conversion->id, $start->addSeconds(3))['allocated_minor'])->toBe(0)
            ->and($evidence->forConversion((string) $conversion->id, $start->addSeconds(5))['payout_id'])->toBe((string) $second->affiliate_payout_id);
    } finally {
        CarbonImmutable::setTestNow();
    }
})->with(['cancelled', 'failed']);
