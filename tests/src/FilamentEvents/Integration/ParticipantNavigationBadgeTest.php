<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Features\Registrations\Models\EventRegistrationParticipant;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\FilamentEvents\Resources\EventRegistrationParticipantResource;
use Illuminate\Support\Facades\Gate;

final class ParticipantScopedEvent extends Event {}

final class ParticipantScopedRegistration extends EventRegistration {}

final class DenyParticipantBadgePolicy
{
    public function viewAny(): bool
    {
        return false;
    }
}

beforeEach(function (): void {
    config()->set('events.features.owner.enabled', false);
    $this->actingAs(User::factory()->create());
});

it('computes the participant navigation badge from the owner-safe resource query', function (): void {
    Gate::before(static fn (): bool => true);

    $registration = EventRegistration::factory()->create();

    EventRegistrationParticipant::factory()->create([
        'event_registration_id' => $registration->id,
        'event_id' => $registration->event_id,
    ]);

    expect(EventRegistrationParticipantResource::getNavigationBadge())->toBe('1');
});

it('hides the participant navigation badge when viewAny is denied', function (): void {
    Gate::policy(ModelResolver::registrationParticipantClass(), DenyParticipantBadgePolicy::class);

    expect(EventRegistrationParticipantResource::getNavigationBadge())->toBeNull();
});

it('scopes participant queries through configured registration and event models', function (): void {
    config()->set('events.features.owner.enabled', true);
    config()->set('events.features.owner.include_global', false);
    config()->set('events.features.owner.auto_assign_on_create', true);
    config()->set('events.models.event', ParticipantScopedEvent::class);
    config()->set('events.models.registration', ParticipantScopedRegistration::class);

    Gate::before(static fn (): bool => true);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $createGraph = function (User $owner, string $suffix): EventRegistrationParticipant {
        return OwnerContext::withOwner($owner, function () use ($suffix): EventRegistrationParticipant {
            $event = Event::factory()->create([
                'title' => 'Scoped Event ' . $suffix,
                'slug' => 'scoped-event-' . $suffix,
            ]);

            $registration = EventRegistration::factory()->create(['event_id' => $event->id]);

            return EventRegistrationParticipant::factory()->create([
                'event_registration_id' => $registration->id,
                'event_id' => $event->id,
            ]);
        });
    };

    $participantA = $createGraph($ownerA, 'a');
    $participantB = $createGraph($ownerB, 'b');

    expect(OwnerContext::withOwner(
        $ownerA,
        fn (): array => EventRegistrationParticipantResource::getEloquentQuery()->pluck('id')->all(),
    ))->toBe([$participantA->id])
        ->and(OwnerContext::withOwner(
            $ownerB,
            fn (): array => EventRegistrationParticipantResource::getEloquentQuery()->pluck('id')->all(),
        ))->toBe([$participantB->id]);
});
