<?php

declare(strict_types=1);

use AIArmada\Rewards\Enums\RewardPayoutRequestStatus;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('keeps the provider cancellation and reconciliation phases in the payout state graph', function (): void {
    expect(RewardPayoutRequestStatus::Approved->canTransitionTo(RewardPayoutRequestStatus::Cancelled))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Requested->canTransitionTo(RewardPayoutRequestStatus::Cancelled))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Submitted->canTransitionTo(RewardPayoutRequestStatus::Cancelling))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Cancelling->canTransitionTo(RewardPayoutRequestStatus::CancelConfirmed))->toBeTrue()
        ->and(RewardPayoutRequestStatus::CancelConfirmed->canTransitionTo(RewardPayoutRequestStatus::Cancelled))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Unknown->canTransitionTo(RewardPayoutRequestStatus::Cancelled))->toBeFalse()
        ->and(RewardPayoutRequestStatus::Unknown->canTransitionTo(RewardPayoutRequestStatus::Cancelling))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Submitting->canTransitionTo(RewardPayoutRequestStatus::Reconciling))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Reconciling->canTransitionTo(RewardPayoutRequestStatus::Confirmed))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Reconciling->canTransitionTo(RewardPayoutRequestStatus::Submitted))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Reconciling->canTransitionTo(RewardPayoutRequestStatus::Submitting))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Reconciling->canTransitionTo(RewardPayoutRequestStatus::Confirming))->toBeTrue()
        ->and(RewardPayoutRequestStatus::Cancelled->canTransitionTo(RewardPayoutRequestStatus::Approved))->toBeFalse()
        ->and(RewardPayoutRequestStatus::Confirmed->canTransitionTo(RewardPayoutRequestStatus::Unknown))->toBeFalse();
});

it('refuses an invalid persisted payout transition', function (): void {
    $request = RewardPayoutRequest::factory()->create([
        'status' => RewardPayoutRequestStatus::Cancelled,
        'cancelled_at' => now('UTC'),
    ]);

    expect(fn () => $request->forceFill(['status' => RewardPayoutRequestStatus::Approved])->save())
        ->toThrow(LogicException::class, 'Invalid reward payout request status transition.');
});

it('serializes the cancellation claim and confirmation phase durably', function (): void {
    $request = RewardPayoutRequest::factory()->create([
        'status' => RewardPayoutRequestStatus::Submitted,
        'external_payout_id' => 'op-phase',
        'submitted_at' => now('UTC'),
    ]);

    DB::table($request->getTable())->where('id', $request->getKey())->update([
        'status' => RewardPayoutRequestStatus::Cancelling->value,
        'evidence' => json_encode([
            'cancellation' => [
                'previous_status' => RewardPayoutRequestStatus::Submitted->value,
                'started_at' => now('UTC')->toIso8601String(),
                'token' => (string) Str::uuid(),
            ],
        ], JSON_THROW_ON_ERROR),
    ]);

    $cancelling = $request->refresh();

    expect($cancelling->status)->toBe(RewardPayoutRequestStatus::Cancelling)
        ->and($cancelling->evidence['cancellation']['previous_status'])->toBe(RewardPayoutRequestStatus::Submitted->value);

    $cancelling->forceFill(['status' => RewardPayoutRequestStatus::CancelConfirmed])->save();

    expect($cancelling->refresh()->status)->toBe(RewardPayoutRequestStatus::CancelConfirmed);
});
