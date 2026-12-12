<?php

declare(strict_types=1);

use AIArmada\Communications\Contracts\DeliveryFencing;
use AIArmada\Communications\Enums\CommunicationCategory;
use AIArmada\Communications\Enums\CommunicationDirection;
use AIArmada\Communications\Enums\CommunicationPriority;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Features\Delivery\Models\CommunicationAttempt;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Support\GuardedDeliverySend;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** @return array{Communication, CommunicationDelivery, CommunicationAttempt} */
function cancelledFencingFixture(): array
{
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'cancelled-fencing-transaction',
        'status' => CommunicationStatus::Queued,
    ]);
    $communication->save();

    $recipient = CommunicationRecipient::create([
        'communication_id' => $communication->id,
        'role' => 'to',
    ]);

    $delivery = (new CommunicationDelivery)->forceFill([
        'communication_id' => $communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'smtp',
        'status' => DeliveryStatus::Sending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $delivery->save();

    $attempt = DB::transaction(fn (): CommunicationAttempt => GuardedDeliverySend::startExternalAttempt($delivery->id, $delivery));
    Communication::query()->whereKey($communication->id)->update(['cancelled_at' => CarbonImmutable::now()]);

    return [$communication->refresh(), $delivery->refresh(), $attempt];
}

it('restores cancellation atomically through fencing entry points without a caller transaction', function (string $operation): void {
    [$communication, $delivery, $attempt] = cancelledFencingFixture();
    expect(DB::connection()->transactionLevel())->toBe(0);

    $result = match ($operation) {
        'sent' => app(DeliveryFencing::class)->recordExternalSent($communication->id, $delivery->id, $attempt->id),
        'failure' => app(DeliveryFencing::class)->recordExternalFailure($communication->id, $delivery->id, $attempt->id, 'provider failure'),
        'claim' => GuardedDeliverySend::claim($delivery->id, $communication->id),
        'external claim' => GuardedDeliverySend::claimExternal($delivery->id, $communication->id),
    };

    expect($result)->toBe(in_array($operation, ['sent', 'failure'], true) ? false : null)
        ->and($communication->fresh()->status)->toBe(CommunicationStatus::Cancelled)
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::Cancelled)
        ->and(DB::connection()->transactionLevel())->toBe(0);
})->with(['sent', 'failure', 'claim', 'external claim']);

it('rolls back delivery cancellation when the communication status save is vetoed', function (): void {
    [$communication, $delivery, $attempt] = cancelledFencingFixture();

    Communication::saving(static fn (Communication $candidate): ?bool => $candidate->is($communication) && $candidate->status === CommunicationStatus::Cancelled ? false : null);

    expect(fn () => app(DeliveryFencing::class)->recordExternalSent($communication->id, $delivery->id, $attempt->id))
        ->toThrow(RuntimeException::class, 'Communication cancellation restoration was cancelled.')
        ->and($delivery->fresh()->status)->toBe(DeliveryStatus::Sending)
        ->and($communication->fresh()->status)->toBe(CommunicationStatus::Queued)
        ->and(DB::connection()->transactionLevel())->toBe(0);
});
