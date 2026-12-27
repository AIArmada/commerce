<?php

declare(strict_types=1);

use AIArmada\Rewards\Data\RewardReservationSubmissionStatus;
use AIArmada\Rewards\Enums\RewardPointLotStatus;
use AIArmada\Rewards\Features\Points\Actions\CreditRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\DebitRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\ExpireRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\MarkRewardReservationSubmittedAction;
use AIArmada\Rewards\Features\Points\Actions\RefundRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\ReleaseRewardPointsAction;
use AIArmada\Rewards\Features\Points\Actions\ReserveRewardPointsAction;
use AIArmada\Rewards\Features\Points\Api\RewardPointsApi;
use AIArmada\Rewards\Features\Points\Models\RewardPointBucket;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Models\RewardPointMovement;
use AIArmada\Rewards\Features\Points\Queries\RewardPointLedger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function pointsIdentity(string $suffix = ''): array
{
    return ['user', (string) Str::uuid(), 'pts-fam-' . $suffix . Str::lower(Str::random(4)), 'pts'];
}

it('credits idempotent source-linked lots and reconciles buckets exactly', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('a');

    $first = CreditRewardPointsAction::run($type, $recipient, $family, $unit, 100, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-12-01T00:00:00Z'), null, null, 'op:recon-1', 'system', null, 'test-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    $replay = CreditRewardPointsAction::run($type, $recipient, $family, $unit, 100, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-12-01T00:00:00Z'), null, null, 'op:recon-1', 'system', null, 'test-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

    expect((string) $replay->getKey())->toBe((string) $first->getKey())
        ->and(RewardPointLot::query()->count())->toBe(1)
        ->and(RewardPointMovement::query()->count())->toBe(1);

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 40, CarbonImmutable::parse('2026-08-01T00:00:00Z'), null, null, null, 'op:recon-2', 'system', null, 'test-credit', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

    $at = CarbonImmutable::parse('2026-07-01T00:00:00Z');
    $buckets = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, $at);

    expect($buckets->available)->toBe(100)
        ->and($buckets->pending)->toBe(40)
        ->and($buckets->total())->toBe(140);
});

it('reserves oldest-expiring first and refuses to spend reserved or pending value', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('b');

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 50, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-10T00:00:00Z'), null, null, 'op:rsv-a', 'system', null, 'c', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 50, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-09-10T00:00:00Z'), null, null, 'op:rsv-b', 'system', null, 'c', CarbonImmutable::parse('2026-06-01T00:00:00Z'));

    $movements = ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 60, 'rsv:oldest-1', 'hold-order', CarbonImmutable::parse('2026-06-05T00:00:00Z'));

    expect($movements)->toHaveCount(2);

    $lots = RewardPointLot::query()->orderBy('expires_at')->get();
    $byLot = collect($movements)->mapWithKeys(fn (RewardPointMovement $m): array => [(string) $m->lot_id => (int) $m->delta])->all();

    expect($byLot[(string) $lots[0]->getKey()])->toBe(50)
        ->and($byLot[(string) $lots[1]->getKey()])->toBe(10);

    $replay = ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 60, 'rsv:oldest-1', 'hold-order', CarbonImmutable::parse('2026-06-05T00:00:00Z'));

    expect($replay)->toHaveCount(2)
        ->and(RewardPointMovement::query()->where('kind', 'reserve')->count())->toBe(2);

    $buckets = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-06-06T00:00:00Z'));

    expect($buckets->available)->toBe(40)
        ->and($buckets->reserved)->toBe(60);

    expect(fn () => DebitRewardPointsAction::run($type, $recipient, $family, $unit, 41, 'spend:over-1', 'overspend', null, CarbonImmutable::parse('2026-06-06T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'Insufficient available');
});

it('releases to available when unexpired and expires immediately after expiry', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('c');

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 30, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-01T00:00:00Z'), null, null, 'op:rel-a', 'system', null, 'c', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 30, 'rsv:rel-1', 'hold', CarbonImmutable::parse('2026-06-05T00:00:00Z'));

    $released = ReleaseRewardPointsAction::run('rsv:rel-1', 'order-cancelled', CarbonImmutable::parse('2026-06-10T00:00:00Z'));

    expect($released[0]->kind->value)->toBe('release');

    $buckets = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-06-11T00:00:00Z'));

    expect($buckets->available)->toBe(30)
        ->and($buckets->reserved)->toBe(0);

    ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 30, 'rsv:rel-2', 'hold', CarbonImmutable::parse('2026-06-12T00:00:00Z'));

    $expired = ReleaseRewardPointsAction::run('rsv:rel-2', 'late-cancel', CarbonImmutable::parse('2026-07-02T00:00:00Z'));

    expect($expired[0]->kind->value)->toBe('expire');

    $after = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-07-03T00:00:00Z'));

    expect($after->available)->toBe(0)
        ->and($after->expired)->toBe(30);
});

it('captures reservations exactly and debits available without going negative', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('d');

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 25, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:cap-a', 'system', null, 'c', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 15, 'rsv:cap-1', 'hold', CarbonImmutable::parse('2026-06-05T00:00:00Z'));

    expect(fn () => DebitRewardPointsAction::run($type, $recipient, $family, $unit, 10, 'spend:cap-partial', 'partial', 'rsv:cap-1', CarbonImmutable::parse('2026-06-06T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'exact reserved amount');

    $captured = DebitRewardPointsAction::run($type, $recipient, $family, $unit, 15, 'spend:cap-full', 'capture', 'rsv:cap-1', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

    expect($captured)->toHaveCount(1)
        ->and($captured[0]->linked_movement_id)->not->toBeNull();

    $buckets = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-06-07T00:00:00Z'));

    expect($buckets->reserved)->toBe(0)
        ->and($buckets->spent)->toBe(15)
        ->and($buckets->available)->toBe(10);

    $direct = DebitRewardPointsAction::run($type, $recipient, $family, $unit, 10, 'spend:direct-1', 'spend', null, CarbonImmutable::parse('2026-06-08T00:00:00Z'));
    $replay = DebitRewardPointsAction::run($type, $recipient, $family, $unit, 10, 'spend:direct-1', 'spend', null, CarbonImmutable::parse('2026-06-08T00:00:00Z'));

    expect($replay)->toHaveCount(count($direct));

    $final = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-06-09T00:00:00Z'));

    expect($final->available)->toBe(0)
        ->and($final->spent)->toBe(25);
});

it('expires only unreserved remainders while reservations survive until resolution', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('e');

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 100, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-07-01T00:00:00Z'), null, null, 'op:exp-a', 'system', null, 'c', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 30, 'rsv:exp-1', 'hold', CarbonImmutable::parse('2026-06-05T00:00:00Z'));

    $expired = ExpireRewardPointsAction::run($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-07-02T00:00:00Z'));

    expect($expired)->toHaveCount(1)
        ->and((int) $expired[0]->delta)->toBe(70);

    $lot = RewardPointLot::query()->firstOrFail();

    expect($lot->status)->toBe(RewardPointLotStatus::Open)
        ->and($lot->expired_at)->not->toBeNull();

    $buckets = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-07-03T00:00:00Z'));

    expect($buckets->expired)->toBe(70)
        ->and($buckets->reserved)->toBe(30)
        ->and($buckets->available)->toBe(0);

    $replay = ExpireRewardPointsAction::run($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-07-04T00:00:00Z'));

    expect($replay)->toBe([]);

    ReleaseRewardPointsAction::run('rsv:exp-1', 'late-cancel', CarbonImmutable::parse('2026-07-05T00:00:00Z'));

    $settled = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-07-06T00:00:00Z'));

    expect($settled->expired)->toBe(100)
        ->and($settled->reserved)->toBe(0);
});

it('refunds linked debits into new lots capped at the debited amount', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('f');

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 50, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:ref-a', 'system', null, 'c', CarbonImmutable::parse('2026-06-01T00:00:00Z'));
    DebitRewardPointsAction::run($type, $recipient, $family, $unit, 20, 'spend:ref-1', 'spend', null, CarbonImmutable::parse('2026-06-05T00:00:00Z'));

    $refunds = RefundRewardPointsAction::run('refund:ref-1', 'spend:ref-1', 12, 'partial-refund', CarbonImmutable::parse('2026-06-06T00:00:00Z'));

    expect($refunds)->toHaveCount(1)
        ->and($refunds[0]->kind->value)->toBe('refund')
        ->and(RewardPointLot::query()->count())->toBe(2);

    $buckets = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-06-07T00:00:00Z'));

    expect($buckets->available)->toBe(42)
        ->and($buckets->spent)->toBe(20);

    expect(fn () => RefundRewardPointsAction::run('refund:ref-over', 'spend:ref-1', 9, 'over-refund', CarbonImmutable::parse('2026-06-08T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'unrefunded debited amount');

    expect(fn () => RefundRewardPointsAction::run('refund:ref-unknown', 'spend:unknown-agg', 5, 'no-debit', CarbonImmutable::parse('2026-06-08T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'prior debit aggregate');
});

it('refuses negative, zero, overflowing, and incoherent point operations', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('g');

    expect(fn () => CreditRewardPointsAction::run($type, $recipient, $family, $unit, 0, CarbonImmutable::parse('2026-06-01T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, '1..');

    expect(fn () => CreditRewardPointsAction::run($type, $recipient, $family, 'bad unit!', 10, CarbonImmutable::parse('2026-06-01T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'Unit');

    expect(fn () => CreditRewardPointsAction::run($type, $recipient, $family, $unit, 10, CarbonImmutable::parse('2026-06-01T00:00:00Z'), CarbonImmutable::parse('2026-06-01T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'after availability');

    expect(fn () => ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 10, 'rsv:empty-1', 'hold', CarbonImmutable::parse('2026-06-05T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'Insufficient available');

    expect(fn () => ReleaseRewardPointsAction::run('rsv:unknown-1', 'x', CarbonImmutable::parse('2026-06-05T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'Unknown reservation');
});

it('rejects foreign reservation capture and replay without spending points', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('capture-owner');
    [, $otherRecipient, $otherFamily] = pointsIdentity('capture-foreign');
    $at = CarbonImmutable::parse('2026-06-05T00:00:00Z');

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 25, $at, null, null, null, 'op:cap-owner');
    ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 15, 'rsv:cap-owner', 'hold', $at);

    foreach ([[$otherRecipient, $family, $unit], [$recipient, $otherFamily, $unit], [$recipient, $family, 'other']] as [$wrongRecipient, $wrongFamily, $wrongUnit]) {
        expect(fn () => DebitRewardPointsAction::run($type, $wrongRecipient, $wrongFamily, $wrongUnit, 15, 'spend:cap-owner', 'capture', 'rsv:cap-owner', $at))
            ->toThrow(InvalidArgumentException::class, 'different recipient, family, or unit');
    }

    expect(RewardPointMovement::query()->where('kind', 'debit')->count())->toBe(0);

    DebitRewardPointsAction::run($type, $recipient, $family, $unit, 15, 'spend:cap-owner', 'capture', 'rsv:cap-owner', $at);

    expect(fn () => DebitRewardPointsAction::run($type, $otherRecipient, $family, $unit, 15, 'spend:cap-owner', 'capture', 'rsv:cap-owner', $at))
        ->toThrow(InvalidArgumentException::class, 'different recipient, family, or unit');

    expect(RewardPointMovement::query()->where('kind', 'debit')->count())->toBe(1);
});

it('refunds a captured reservation only for its bound recipient and reservation', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('refund-owner');
    [, $otherRecipient] = pointsIdentity('refund-foreign');
    $at = CarbonImmutable::parse('2026-06-05T00:00:00Z');
    $api = app(RewardPointsApi::class);

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 25, $at, null, null, null, 'op:refund-owner');
    $api->reserve($type, $recipient, $family, $unit, 15, 'rsv:refund-owner', 'hold', $at);
    $api->capture('rsv:refund-owner', $type, $recipient, 'spend:refund-owner', 'capture', $at, 'system', null);

    expect(fn () => $api->refundCapture('rsv:refund-owner', $type, $otherRecipient, 'spend:refund-owner', 'refund:owner', 'refund', $at, 'system', null))
        ->toThrow(InvalidArgumentException::class, 'different reservation or recipient');

    expect(fn () => $api->refundCapture('rsv:other', $type, $recipient, 'spend:refund-owner', 'refund:owner', 'refund', $at, 'system', null))
        ->toThrow(InvalidArgumentException::class, 'different reservation or recipient');

    expect(RewardPointMovement::query()->where('kind', 'refund')->count())->toBe(0);

    $api->refundCapture('rsv:refund-owner', $type, $recipient, 'spend:refund-owner', 'refund:owner', 'refund', $at, 'system', null);
    $api->refundCapture('rsv:refund-owner', $type, $recipient, 'spend:refund-owner', 'refund:owner', 'refund', $at, 'system', null);

    expect(RewardPointMovement::query()->where('kind', 'refund')->count())->toBe(1)
        ->and(RewardPointLedger::balancesFor($type, $recipient, $family, $unit, $at)->available)->toBe(25);
});

it('binds submission replays to the recorded reference and timestamps delivery', function (): void {
    $at = CarbonImmutable::parse('2026-06-05T00:00:00Z');
    $sending = RewardReservationSubmissionStatus::Sending->value;
    $delivered = RewardReservationSubmissionStatus::Delivered->value;

    $first = MarkRewardReservationSubmittedAction::run('rsv:handoff-reference', $sending, 'ref-a', $at);

    expect(fn () => MarkRewardReservationSubmittedAction::run('rsv:handoff-reference', $sending, 'ref-b', $at))
        ->toThrow(InvalidArgumentException::class, 'different reference');

    $replay = MarkRewardReservationSubmittedAction::run('rsv:handoff-reference', $sending, 'ref-a', $at);
    expect($replay->getKey())->toBe($first->getKey());

    $resolved = MarkRewardReservationSubmittedAction::run('rsv:handoff-reference', $delivered, 'receipt-a', $at->addMinute());
    expect($resolved->resolved_at?->equalTo($at->addMinute()))->toBeTrue();

    expect(fn () => MarkRewardReservationSubmittedAction::run('rsv:handoff-reference', RewardReservationSubmissionStatus::Failed->value, null, $at))
        ->toThrow(InvalidArgumentException::class, 'terminal');
});

it('leaves the expiry stamp to the sweep after an after-expiry release', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('c1');

    CreditRewardPointsAction::run(
        $type,
        $recipient,
        $family,
        $unit,
        100,
        CarbonImmutable::parse('2026-06-01T00:00:00Z'),
        CarbonImmutable::parse('2026-07-01T00:00:00Z'),
        null,
        null,
        'op:c1-lot',
        'system',
        null,
        'c1-credit',
        CarbonImmutable::parse('2026-06-01T00:00:00Z'),
    );

    ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 40, 'rsv:c1', 'c1-hold', CarbonImmutable::parse('2026-06-10T00:00:00Z'));

    $released = ReleaseRewardPointsAction::run('rsv:c1', 'late-release', CarbonImmutable::parse('2026-07-02T00:00:00Z'));

    expect($released)->toHaveCount(1)
        ->and($released[0]->kind->value)->toBe('expire')
        ->and((int) $released[0]->delta)->toBe(40);

    $lot = RewardPointLot::query()->firstOrFail();

    expect($lot->expired_at)->toBeNull()
        ->and($lot->status)->toBe(RewardPointLotStatus::Open);

    $swept = ExpireRewardPointsAction::run(
        $type,
        $recipient,
        $family,
        $unit,
        CarbonImmutable::parse('2026-07-03T00:00:00Z'),
    );

    expect($swept)->toHaveCount(1)
        ->and((int) $swept[0]->delta)->toBe(60);

    $lot->refresh();

    expect($lot->expired_at)->not->toBeNull()
        ->and($lot->status)->toBe(RewardPointLotStatus::Expired)
        ->and(RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-07-03T00:00:00Z'))->expired)->toBe(100);
});

it('keeps point bucket sequence and credit counters equal to the immutable lots', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('bucket');

    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 30, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:bucket-1');
    CreditRewardPointsAction::run($type, $recipient, $family, $unit, 20, CarbonImmutable::parse('2026-06-02T00:00:00Z'), null, null, null, 'op:bucket-2');

    $bucket = RewardPointBucket::query()
        ->where('recipient_type', $type)
        ->where('recipient_id', $recipient)
        ->where('family_key', $family)
        ->where('unit', $unit)
        ->firstOrFail();

    $lots = RewardPointLot::query()
        ->where('recipient_type', $type)
        ->where('recipient_id', $recipient)
        ->where('family_key', $family)
        ->where('unit', $unit);

    expect($bucket->credited_points)->toBe((int) (clone $lots)->sum('credited_points'))
        ->and($bucket->seq)->toBe((int) (clone $lots)->max('seq'));
});

it('hydrates point balances from one aggregate query instead of movement history', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('aggregate');

    for ($index = 1; $index <= 12; $index++) {
        CreditRewardPointsAction::run(
            $type,
            $recipient,
            $family,
            $unit,
            10,
            CarbonImmutable::parse('2026-06-01T00:00:00Z'),
            null,
            null,
            null,
            'op:aggregate-' . $index,
            'system',
            null,
            'aggregate-credit',
            CarbonImmutable::parse('2026-06-01T00:00:00Z'),
        );
    }

    $queries = 0;

    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    $buckets = RewardPointLedger::balancesFor($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-06-02T00:00:00Z'));

    expect($buckets->available)->toBe(120)
        ->and($queries)->toBeLessThanOrEqual(3);
});

it('rolls back point credits when bucket counter persistence is cancelled', function (): void {
    [$type, $recipient, $family, $unit] = pointsIdentity('cancelled-bucket');

    RewardPointBucket::updating(static fn (): bool => false);

    try {
        expect(fn () => CreditRewardPointsAction::run($type, $recipient, $family, $unit, 30, CarbonImmutable::parse('2026-06-01T00:00:00Z'), null, null, null, 'op:cancelled-bucket'))
            ->toThrow(RuntimeException::class, 'Point bucket sequence allocation was cancelled.');

        expect(RewardPointBucket::query()->where('recipient_id', $recipient)->count())->toBe(0)
            ->and(RewardPointLot::query()->where('recipient_id', $recipient)->count())->toBe(0)
            ->and(RewardPointMovement::query()->count())->toBe(0);
    } finally {
        RewardPointBucket::flushEventListeners();
        RewardPointBucket::clearBootedModels();
    }
});

it('transitions expired lots out of open once active reservations resolve', function (): void {
    foreach (['release', 'capture'] as $mode) {
        [$type, $recipient, $family, $unit] = pointsIdentity('expired-' . $mode);

        CreditRewardPointsAction::run(
            $type,
            $recipient,
            $family,
            $unit,
            100,
            CarbonImmutable::parse('2026-06-01T00:00:00Z'),
            CarbonImmutable::parse('2026-07-01T00:00:00Z'),
            null,
            null,
            'op:expired-' . $mode,
            'system',
            null,
            'expired-credit',
            CarbonImmutable::parse('2026-06-01T00:00:00Z'),
        );
        ReserveRewardPointsAction::run($type, $recipient, $family, $unit, 40, 'rsv:expired-' . $mode, 'hold', CarbonImmutable::parse('2026-06-05T00:00:00Z'));

        $expired = ExpireRewardPointsAction::run($type, $recipient, $family, $unit, CarbonImmutable::parse('2026-07-02T00:00:00Z'));

        expect($expired)->toHaveCount(1);

        $lot = RewardPointLot::query()->where('recipient_id', $recipient)->firstOrFail();

        expect($lot->status)->toBe(RewardPointLotStatus::Open)
            ->and($lot->expired_at)->not->toBeNull();

        if ($mode === 'release') {
            ReleaseRewardPointsAction::run('rsv:expired-' . $mode, 'late-cancel', CarbonImmutable::parse('2026-07-03T00:00:00Z'));
        } else {
            DebitRewardPointsAction::run($type, $recipient, $family, $unit, 40, 'spend:expired-' . $mode, 'capture', 'rsv:expired-' . $mode, CarbonImmutable::parse('2026-07-03T00:00:00Z'));
        }

        expect($lot->refresh()->status)->toBe(RewardPointLotStatus::Expired);
    }
});
