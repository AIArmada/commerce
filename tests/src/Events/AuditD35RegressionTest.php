<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventTicketingDriver;
use AIArmada\Events\Contracts\ResolvesEventTimeExpression;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Catalog\Policies\EventPolicy;
use AIArmada\Events\Features\Governance\Models\EventSubmission;
use AIArmada\Events\Features\Governance\Models\EventSubmissionAttachment;
use AIArmada\Events\Features\Governance\Models\EventSubmissionLog;
use AIArmada\Events\Features\Governance\Policies\EventSubmissionPolicy;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Policies\EventRegistrationPolicy;
use AIArmada\Events\Platform\EventOwnerResolver;
use AIArmada\Events\Platform\EventSubmissionOwnerScope;
use AIArmada\Events\Traits\OwnsEvents as OwnsEventsTrait;
use AIArmada\Inventory\Enums\MovementType;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Features\Stock\Services\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class AuditD35CustomSubmission extends EventSubmission {}

final class AuditD35EventOwner extends Model
{
    use OwnsEventsTrait;
}

it('denies guests through event policies when owner scoping is disabled', function (): void {
    config()->set('events.owner.enabled', false);
    config()->set('commerce-support.owner.enabled', false);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $event = Event::factory()->create();
    $registration = EventRegistration::factory()->create(['event_id' => $event->getKey()]);
    $eventSubmission = EventSubmission::factory()->create([
        'event_id' => $event->getKey(),
        'target_type' => $owner->getMorphClass(),
        'target_id' => $owner->getKey(),
    ]);
    $standaloneSubmission = EventSubmission::factory()->create([
        'target_type' => $owner->getMorphClass(),
        'target_id' => $owner->getKey(),
    ]);

    $eventPolicy = new EventPolicy;
    $registrationPolicy = new EventRegistrationPolicy;
    $submissionPolicy = new EventSubmissionPolicy;

    expect($eventPolicy->create(null))->toBeFalse()
        ->and($eventPolicy->view(null, $event))->toBeFalse()
        ->and($eventPolicy->update(null, $event))->toBeFalse()
        ->and($eventPolicy->delete(null, $event))->toBeFalse()
        ->and($eventPolicy->publish(null, $event))->toBeFalse()
        ->and($eventPolicy->archive(null, $event))->toBeFalse()
        ->and($eventPolicy->cancel(null, $event))->toBeFalse()
        ->and($eventPolicy->manageAdmissions(null, $event))->toBeFalse()
        ->and($registrationPolicy->viewAny(null))->toBeFalse()
        ->and($registrationPolicy->create(null))->toBeFalse()
        ->and($registrationPolicy->view(null, $registration))->toBeFalse()
        ->and($registrationPolicy->update(null, $registration))->toBeFalse()
        ->and($registrationPolicy->delete(null, $registration))->toBeFalse()
        ->and($registrationPolicy->requestRefund(null, $registration))->toBeFalse()
        ->and($submissionPolicy->create(null))->toBeFalse()
        ->and($submissionPolicy->view(null, $eventSubmission))->toBeFalse()
        ->and($submissionPolicy->view(null, $standaloneSubmission))->toBeFalse()
        ->and($submissionPolicy->update(null, $eventSubmission))->toBeFalse()
        ->and($submissionPolicy->update(null, $standaloneSubmission))->toBeFalse()
        ->and($submissionPolicy->delete(null, $eventSubmission))->toBeFalse()
        ->and($submissionPolicy->delete(null, $standaloneSubmission))->toBeFalse()
        ->and($eventPolicy->create($owner))->toBeTrue()
        ->and($eventPolicy->update($owner, $event))->toBeTrue()
        ->and($registrationPolicy->viewAny($owner))->toBeTrue()
        ->and($registrationPolicy->update($owner, $registration))->toBeTrue()
        ->and($submissionPolicy->update($owner, $eventSubmission))->toBeTrue()
        ->and($submissionPolicy->update($owner, $standaloneSubmission))->toBeTrue();

    $event->assignOwner($owner);
    $event->save();
    $event->unsetRelation('owner');
    $registration->unsetRelation('event');
    $eventSubmission->unsetRelation('event');

    expect($eventPolicy->update($other, $event))->toBeFalse()
        ->and($eventPolicy->update($owner, $event))->toBeTrue()
        ->and($registrationPolicy->update($other, $registration))->toBeFalse()
        ->and($registrationPolicy->update($owner, $registration))->toBeTrue()
        ->and($submissionPolicy->update($other, $eventSubmission))->toBeFalse()
        ->and($submissionPolicy->update($owner, $eventSubmission))->toBeTrue()
        ->and($submissionPolicy->update($other, $standaloneSubmission))->toBeFalse()
        ->and($submissionPolicy->update($owner, $standaloneSubmission))->toBeTrue();
});

it('isolates submission logs and attachments when the configured submission model is overridden', function (): void {
    config()->set('events.owner.enabled', true);
    config()->set('events.owner.include_global', false);
    config()->set('events.models.submission', AuditD35CustomSubmission::class);
    EventSubmissionOwnerScope::register();

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $submissionA = OwnerContext::withOwner($ownerA, fn (): AuditD35CustomSubmission => AuditD35CustomSubmission::query()->create([
        'target_type' => $ownerA->getMorphClass(),
        'target_id' => $ownerA->getKey(),
        'status' => 'pending',
        'submitted_at' => now(),
    ]));
    $submissionB = OwnerContext::withOwner($ownerB, fn (): AuditD35CustomSubmission => AuditD35CustomSubmission::query()->create([
        'target_type' => $ownerB->getMorphClass(),
        'target_id' => $ownerB->getKey(),
        'status' => 'pending',
        'submitted_at' => now(),
    ]));

    [$logA, $attachmentA] = OwnerContext::withOwner($ownerA, fn (): array => [
        EventSubmissionLog::factory()->create(['event_submission_id' => $submissionA->getKey()]),
        EventSubmissionAttachment::factory()->create(['event_submission_id' => $submissionA->getKey()]),
    ]);

    [$logB, $attachmentB] = OwnerContext::withOwner($ownerB, fn (): array => [
        EventSubmissionLog::factory()->create(['event_submission_id' => $submissionB->getKey()]),
        EventSubmissionAttachment::factory()->create(['event_submission_id' => $submissionB->getKey()]),
    ]);

    OwnerContext::withOwner($ownerA, function () use ($attachmentA, $logA, $submissionA, $submissionB): void {
        expect(EventSubmissionLog::query()->pluck('id')->all())->toBe([$logA->getKey()])
            ->and(EventSubmissionAttachment::query()->pluck('id')->all())->toBe([$attachmentA->getKey()])
            ->and(AuditD35CustomSubmission::query()->pluck('id')->all())->toBe([$submissionA->getKey()])
            ->and(fn () => EventSubmissionLog::factory()->create(['event_submission_id' => $submissionB->getKey()]))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => EventSubmissionAttachment::factory()->create(['event_submission_id' => $submissionB->getKey()]))
            ->toThrow(AuthorizationException::class);
    });

    OwnerContext::withOwner($ownerB, function () use ($attachmentB, $logB, $submissionA, $submissionB): void {
        expect(EventSubmissionLog::query()->pluck('id')->all())->toBe([$logB->getKey()])
            ->and(EventSubmissionAttachment::query()->pluck('id')->all())->toBe([$attachmentB->getKey()])
            ->and(AuditD35CustomSubmission::query()->pluck('id')->all())->toBe([$submissionB->getKey()])
            ->and(fn () => EventSubmissionLog::factory()->create(['event_submission_id' => $submissionA->getKey()]))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => EventSubmissionAttachment::factory()->create(['event_submission_id' => $submissionA->getKey()]))
            ->toThrow(AuthorizationException::class);
    });
});

it('resolves event owners through configured owner columns', function (): void {
    config()->set('events.owner.enabled', true);
    config()->set('events.owner.include_global', false);
    config()->set('events.owner.owner_type_column', 'd35_event_owner_type');
    config()->set('events.owner.owner_id_column', 'd35_event_owner_id');

    Schema::table((new Event)->getTable(), function (Blueprint $table): void {
        $table->string('d35_event_owner_type')->nullable();
        $table->string('d35_event_owner_id')->nullable();
    });

    $owner = User::factory()->create();
    $event = OwnerContext::withOwner($owner, fn (): Event => Event::factory()->create());

    expect($event->getAttribute('d35_event_owner_id'))->toBe($owner->getKey())
        ->and(OwnerContext::withOwner(
            $owner,
            fn (): ?Model => EventOwnerResolver::resolve((string) $event->getKey()),
        )?->getKey())->toBe($owner->getKey());
});

it('uses configured owner columns for owned events relations', function (): void {
    config()->set('events.owner.enabled', false);
    config()->set('events.owner.owner_type_column', 'd35_owned_owner_type');
    config()->set('events.owner.owner_id_column', 'd35_owned_owner_id');

    Schema::table((new Event)->getTable(), function (Blueprint $table): void {
        $table->string('d35_owned_owner_type')->nullable();
        $table->string('d35_owned_owner_id')->nullable();
    });

    $owner = new AuditD35EventOwner;
    $owner->forceFill(['id' => (string) Str::uuid()]);
    $event = Event::factory()->create();
    $event->assignOwner($owner);
    $event->save();

    expect($event->getAttribute('d35_owned_owner_id'))->toBe($owner->getKey())
        ->and($owner->ownedEvents()->pluck('id')->all())->toBe([$event->getKey()]);
});

it('restores refunded ticket inventory across multiple shipments from the same location', function (): void {
    config()->set('events.owner.enabled', false);
    config()->set('inventory.owner.enabled', false);
    config()->set('ticketing.owner.enabled', false);

    $location = InventoryLocation::factory()->create();
    $event = Event::factory()->create();
    $ticketType = createEventTicketType($event);
    $reason = 'event_registration_item_refunded:item-same-location';

    foreach ([3, 3] as $quantity) {
        InventoryMovement::query()->create([
            'inventoryable_type' => $ticketType->getMorphClass(),
            'inventoryable_id' => $ticketType->getKey(),
            'from_location_id' => $location->getKey(),
            'quantity' => $quantity,
            'type' => MovementType::Shipment->value,
            'reference' => 'order-same-location',
            'occurred_at' => now(),
        ]);
    }

    app(InventoryService::class)->receive(
        model: $ticketType,
        locationId: (string) $location->getKey(),
        quantity: 1,
        reason: $reason,
    );

    app(EventTicketingDriver::class)->restoreRefundedRegistrationItemInventory(
        orderId: 'order-same-location',
        orderNumber: null,
        registrationItemId: 'item-same-location',
        ticketTypeId: (string) $ticketType->getKey(),
        quantity: 6,
    );

    $restored = (int) InventoryMovement::query()
        ->where('type', MovementType::Receipt->value)
        ->where('reason', $reason)
        ->where('inventoryable_type', $ticketType->getMorphClass())
        ->where('inventoryable_id', $ticketType->getKey())
        ->sum('quantity');

    expect($restored)->toBe(6);
});

it('resolves time expressions through the default resolver binding', function (): void {
    config()->set('events.owner.enabled', false);
    config()->set('events.time_expressions.resolver', null);

    $event = Event::factory()->create();
    $resolvedAt = CarbonImmutable::parse('2026-07-01T09:00:00Z');
    $expression = EventTimeExpression::query()->create([
        'event_id' => $event->getKey(),
        'time_mode' => 'fixed',
        'resolved_starts_at' => $resolvedAt,
    ]);

    expect(app(ResolvesEventTimeExpression::class))->toBeInstanceOf(ResolvesEventTimeExpression::class)
        ->and($expression->resolveExpression()?->format(DATE_ATOM))->toBe($resolvedAt->format(DATE_ATOM));
});
