<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsEventDeliveryProducerTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Enums\CommunicationCategory;
use AIArmada\Communications\Enums\CommunicationDirection;
use AIArmada\Communications\Enums\CommunicationPriority;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Events\DeliveryDelivered;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Features\Delivery\Actions\TransitionDeliveryAction;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Models\Communication;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(SignalsEventDeliveryProducerTestCase::class);

it('records actual committed delivery transitions only with property consent and no destination data', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    OwnerContext::withOwner($owner, function (): void {
        $property = TrackedProperty::query()->create(['name' => 'Communication producer', 'slug' => 'communication-producer']);
        $communication = (new Communication)->forceFill([
            'direction' => CommunicationDirection::Outbound,
            'category' => CommunicationCategory::Transactional,
            'priority' => CommunicationPriority::Normal,
            'purpose' => 'signals-delivery-test',
            'status' => CommunicationStatus::Draft,
        ]);
        $communication->save();
        $recipient = CommunicationRecipient::query()->create(['communication_id' => $communication->id, 'role' => 'to']);
        $delivery = static function () use ($communication, $recipient): CommunicationDelivery {
            $record = (new CommunicationDelivery)->forceFill([
                'communication_id' => $communication->id,
                'recipient_id' => $recipient->id,
                'channel' => 'mail',
                'provider' => 'array',
                'status' => DeliveryStatus::Sent,
                'attempt_count' => 1,
                'max_attempts' => 3,
                'destination_hint' => 'private@***.com',
            ]);
            $record->save();

            return $record;
        };
        $denied = $delivery();
        $allowed = $delivery();
        $withdrawn = $delivery();
        $deliver = static fn (CommunicationDelivery $record): CommunicationDelivery => app(TransitionDeliveryAction::class)->handle($record->fresh(), DeliveryStatus::Delivered);

        $deliver($denied);
        expect($denied->fresh()->status)->toBe(DeliveryStatus::Delivered)
            ->and($property->events()->count())->toBe(0);

        $consent = app(ManageSignalConsent::class);
        request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'delivery-subject', ['analytics'], CarbonImmutable::now()->addDay()));

        expect(fn () => DB::transaction(function () use ($deliver, $allowed, $property): void {
            $deliver($allowed);
            expect($allowed->fresh()->status)->toBe(DeliveryStatus::Delivered)
                ->and($property->events()->count())->toBe(0);

            throw new RuntimeException('rollback delivery transition');
        }))->toThrow(RuntimeException::class, 'rollback delivery transition');
        expect($allowed->fresh()->status)->toBe(DeliveryStatus::Sent)
            ->and($property->events()->count())->toBe(0);

        $deliver($allowed);

        app(ProcessSignalInbox::class)->run();

        expect($property->events()->where('event_name', 'communication.delivery.delivered')->count())->toBe(1);
        event(new DeliveryDelivered($allowed->id, $communication->id, $property->owner_type, $property->owner_id, $allowed->fresh()->delivered_at));

        $signal = $property->events()->where('event_name', 'communication.delivery.delivered')->sole();
        expect($signal->source_event_id)->toBe(hash('sha256', $allowed->id))
            ->and($signal->occurred_at->getTimestamp())->toBe($allowed->fresh()->delivered_at->getTimestamp())
            ->and($signal->owner_id)->toBe($property->owner_id)
            ->and($signal->owner_type)->toBe($property->owner_type)
            ->and($signal->properties)->toBeNull()
            ->and($signal->revenue_minor)->toBe(0);

        $consent->withdraw($property->id, 'delivery-subject');
        $deliver($withdrawn);
        expect($withdrawn->fresh()->status)->toBe(DeliveryStatus::Delivered)
            ->and($property->events()->count())->toBe(1);
    });
});
