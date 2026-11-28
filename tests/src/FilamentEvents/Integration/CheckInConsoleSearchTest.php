<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\FilamentEvents\Pages\CheckInConsole;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;

function checkInConsoleResults(CheckInConsole $page, string $search): array
{
    $page->passOrRegistration = $search;

    $method = new ReflectionMethod(CheckInConsole::class, 'getFilteredQuery');
    $method->setAccessible(true);

    return $method->invoke($page)->pluck('pass_no')->all();
}

it('treats like wildcards in the search box as literal characters', function (): void {
    $owner = User::query()->create([
        'name' => 'CheckIn Owner',
        'email' => 'checkin-owner-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($owner, function (): void {
        $tag = uniqid();
        $event = Event::factory()->create();
        $occurrence = EventOccurrence::factory()->create(['event_id' => $event->id]);
        $registration = EventRegistration::factory()->create([
            'event_id' => $event->id,
            'event_occurrence_id' => $occurrence->id,
            'registration_no' => 'REG-' . $tag,
        ]);
        $ticketType = createEventTicketType($event);

        createEventPass($ticketType, $registration, ['pass_no' => 'PASS-' . $tag]);
        createEventPass($ticketType, $registration, ['pass_no' => 'PASS-' . $tag . '2']);

        createEventPass($ticketType, $registration, ['pass_no' => 'ZERO-0-' . $tag]);

        $page = new CheckInConsole;

        expect(checkInConsoleResults($page, 'PASS-' . $tag))->toHaveCount(2)
            ->and(checkInConsoleResults($page, 'PASS-' . $tag . '_'))->toHaveCount(0)
            ->and(checkInConsoleResults($page, 'PASS-' . $tag . '%'))->toHaveCount(0)
            ->and(checkInConsoleResults($page, 'REG-' . $tag))->toHaveCount(3)
            ->and(checkInConsoleResults($page, '  ZERO-0-  '))->toBe(['ZERO-0-' . $tag]);
    });
});

it('lists only eligible events the operator can manage for walk-in check-in', function (): void {
    $operator = User::factory()->create();
    $this->actingAs($operator);
    config(['events.lifecycle.occurrence.walk_in_accepting_statuses' => ['published']]);

    Gate::before(fn (User $actor, string $ability, array $arguments): ?bool => $ability === 'manageAdmissions'
        ? $arguments[0]->title !== 'Walk-in denied'
        : null);

    OwnerContext::withOwner($operator, function (): void {
        $eligible = Event::factory()->create(['title' => 'Walk-in eligible']);
        $denied = Event::factory()->create(['title' => 'Walk-in denied']);
        $closed = Event::factory()->create(['title' => 'Walk-in closed']);

        foreach ([$eligible, $denied] as $event) {
            EventOccurrence::factory()->create(['event_id' => $event->id, 'status' => 'published']);
        }

        EventOccurrence::factory()->create(['event_id' => $closed->id, 'status' => 'scheduled']);

        $page = new CheckInConsole;
        $actions = new ReflectionMethod($page, 'getHeaderActions')->invoke($page);
        $walkIn = collect($actions)->first(fn (Action $action): bool => $action->getName() === 'walkIn');
        $select = $walkIn->getSchema(Schema::make($page))->getComponents()[0];

        expect($select)->toBeInstanceOf(Select::class)
            ->and($select->getSearchResults('Walk-in'))->toBe([$eligible->id => $eligible->title]);
    });
});
