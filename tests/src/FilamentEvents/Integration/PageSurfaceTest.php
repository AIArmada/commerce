<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\FilamentEvents\Pages\ApprovalQueue;
use AIArmada\FilamentEvents\Pages\CheckInConsole;
use AIArmada\FilamentEvents\Pages\EventPublicPreview;
use AIArmada\FilamentEvents\Resources\EventResource\Pages\ViewEvent;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

afterEach(function (): void {
    if (class_exists(Mockery::class)) {
        Mockery::close();
    }
});

it('scopes the special page queries to the current owner', function (): void {
    $createGraph = function (User $owner, string $suffix): array {
        return OwnerContext::withOwner($owner, function () use ($suffix): array {
            $event = Event::factory()->create([
                'title' => 'Event ' . $suffix,
                'slug' => 'event-' . $suffix,
            ]);

            $occurrence = EventOccurrence::factory()->create([
                'event_id' => $event->id,
                'title' => 'Occurrence ' . $suffix,
                'slug' => 'occurrence-' . $suffix,
            ]);

            $session = EventSession::factory()->create([
                'event_id' => $event->id,
                'event_occurrence_id' => $occurrence->id,
                'title' => 'Session ' . $suffix,
                'slug' => 'session-' . $suffix,
            ]);

            $ticketType = createEventTicketType($session);

            $registration = EventRegistration::factory()->create([
                'event_id' => $event->id,
                'event_occurrence_id' => $occurrence->id,
                'event_session_id' => $session->id,
            ]);

            $pass = createEventPass($ticketType, $registration);

            return compact(
                'event',
                'occurrence',
                'session',
                'ticketType',
                'registration',
                'pass',
            );
        });
    };

    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'filament-events-page-owner-a-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'filament-events-page-owner-b-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $ownerAGraph = $createGraph($ownerA, 'a');
    $ownerBGraph = $createGraph($ownerB, 'b');
    $makeTable = fn (): Table => Table::make(Mockery::mock(HasTable::class));

    $ownerAPasses = OwnerContext::withOwner($ownerA, fn (): array => (new CheckInConsole)->table($makeTable())->getQuery()->pluck('id')->all());
    $ownerBPasses = OwnerContext::withOwner($ownerB, fn (): array => (new CheckInConsole)->table($makeTable())->getQuery()->pluck('id')->all());

    $previewPage = new EventPublicPreview;

    // A cross-owner event id must not leak into the preview: mount aborts 404.
    try {
        OwnerContext::withOwner($ownerA, fn () => $previewPage->mount($ownerBGraph['event']->id));
        $previewAborted = null;
    } catch (NotFoundHttpException) {
        $previewAborted = 404;
    }

    expect($ownerAPasses)->toBe([$ownerAGraph['pass']->id])
        ->and($ownerBPasses)->toBe([$ownerBGraph['pass']->id])
        ->and($previewAborted)->toBe(404)
        ->and($previewPage->event)->toBeNull();
});

it('builds the special page header actions', function (): void {
    $pages = [
        new ViewEvent,
        new CheckInConsole,
    ];

    foreach ($pages as $page) {
        $method = new ReflectionMethod($page, 'getHeaderActions');
        $method->setAccessible(true);

        expect($method->invoke($page))->toBeArray()->not->toBeEmpty();
    }
});

final class DenyPageViewAnyPolicy
{
    public function viewAny(): bool
    {
        return false;
    }
}

final class AllowPageViewAnyPolicy
{
    public function viewAny(): bool
    {
        return true;
    }
}

it('authorizes special page access through configured class policies', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Gate::policy(ModelResolver::registrationClass(), DenyPageViewAnyPolicy::class);
    Gate::policy(ModelResolver::submissionClass(), DenyPageViewAnyPolicy::class);

    expect(CheckInConsole::canAccess())->toBeFalse()
        ->and(ApprovalQueue::canAccess())->toBeFalse();

    Gate::policy(ModelResolver::registrationClass(), AllowPageViewAnyPolicy::class);
    Gate::policy(ModelResolver::submissionClass(), AllowPageViewAnyPolicy::class);

    expect(CheckInConsole::canAccess())->toBeTrue()
        ->and(ApprovalQueue::canAccess())->toBeTrue();
});
