<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Events\Contracts\EventLifecycleWorkflow;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSeries;
use AIArmada\Events\Features\Catalog\Models\EventSeriesRule;
use AIArmada\Events\Features\Catalog\Models\EventTemplate;
use AIArmada\Events\Features\Catalog\Models\EventTemplateItem;
use AIArmada\Events\Features\Changes\Actions\DispatchEventChangeChainAction;
use AIArmada\Events\Features\Governance\Actions\SubmitAssignmentRequestAction;
use AIArmada\Events\Features\Governance\Models\EventManagementAssignmentRequest;
use AIArmada\Events\Features\Governance\Models\EventReport;
use AIArmada\Events\Features\Governance\Models\EventSubmission;
use AIArmada\Events\Features\Governance\Models\EventSubmissionAttachment;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

it('fails closed when an owner-protected child query has no owner context', function (): void {
    config()->set('events.features.owner.enabled', true);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    expect(fn (): int => EventOccurrence::query()->count())
        ->toThrow(NoCurrentOwnerException::class);
});

it('isolates event reads and writes by owner', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Event Owner A',
        'email' => 'event-owner-a-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Event Owner B',
        'email' => 'event-owner-b-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $eventA = OwnerContext::withOwner($ownerA, function (): Event {
        return Event::factory()->create();
    });

    $eventB = OwnerContext::withOwner($ownerB, function (): Event {
        return Event::factory()->create();
    });

    $ownerAEventIds = OwnerContext::withOwner($ownerA, function (): array {
        return Event::query()->pluck('id')->all();
    });

    expect($ownerAEventIds)->toEqual([$eventA->id]);

    expect(function () use ($ownerA, $eventB): void {
        OwnerContext::withOwner($ownerA, function () use ($eventB): void {
            OwnerWriteGuard::findOrFailForOwner(Event::class, $eventB->id);
        });
    })->toThrow(AuthorizationException::class);
});

it('isolates event-bound child reads and writes by owner', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    [$eventA, $policyA, $registrationA] = OwnerContext::withOwner($ownerA, function (): array {
        $event = Event::factory()->create();

        return [
            $event,
            EventAccessPolicy::factory()->create(['event_id' => $event->id]),
            EventRegistration::factory()->create(['event_id' => $event->id]),
        ];
    });

    [$eventB, $policyB, $occurrenceB, $registrationB] = OwnerContext::withOwner($ownerB, function (): array {
        $event = Event::factory()->create();

        return [
            $event,
            EventAccessPolicy::factory()->create(['event_id' => $event->id]),
            EventOccurrence::factory()->create(['event_id' => $event->id]),
            EventRegistration::factory()->create(['event_id' => $event->id]),
        ];
    });

    OwnerContext::withOwner($ownerA, function () use ($eventA, $eventB, $occurrenceB, $policyA, $policyB, $registrationA, $registrationB): void {
        expect(EventRegistration::query()->pluck('id')->all())->toBe([$registrationA->id])
            ->and(EventAccessPolicy::query()->pluck('id')->all())->toBe([$policyA->id])
            ->and(EventAccessPolicy::query()->whereKey($policyB)->exists())->toBeFalse()
            ->and(Event::query()->where('slug', $eventA->slug)->value('title'))->toBe($eventA->title)
            ->and(Event::query()->where('slug', $eventB->slug)->exists())->toBeFalse();

        expect(fn () => app(RegistrationServiceInterface::class)->cancel((string) $registrationB->getKey()))
            ->toThrow(ModelNotFoundException::class);

        expect(fn () => app(EventLifecycleWorkflow::class)->complete('occurrence', (string) $occurrenceB->getKey()))
            ->toThrow(ModelNotFoundException::class);

        expect(fn () => EventRegistration::factory()->create([
            'event_id' => $eventB->id,
            'registration_type' => 'individual',
            'status' => 'pending',
            'source' => 'website',
            'total_participants' => 1,
            'currency' => 'MYR',
        ]))->toThrow(AuthorizationException::class);

        expect(fn () => EventAccessPolicy::query()->create([
            'event_id' => $eventB->id,
        ]))->toThrow(AuthorizationException::class);

        app(DispatchEventChangeChainAction::class)->handle(
            eventId: (string) $eventA->getKey(),
            changeType: 'published',
        );

        expect($eventA->changeLogs()->count())->toBe(1);
    });
});

it('keeps ticketable event children owner guarded', function (): void {
    config()->set('events.features.owner.enabled', true);
    config()->set('ticketing.features.owner.enabled', true);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    [, $occurrenceA] = OwnerContext::withOwner($ownerA, function (): array {
        $event = Event::factory()->create();

        return [$event, EventOccurrence::factory()->create(['event_id' => $event->id])];
    });

    $ticketType = OwnerContext::withOwner($ownerA, function () use ($occurrenceA): TicketType {
        return TicketType::factory()->forHost(ticketingHost())->create([
            'ticketable_type' => $occurrenceA->getMorphClass(),
            'ticketable_id' => $occurrenceA->getKey(),
        ]);
    });

    expect($ticketType->exists)->toBeTrue()
        ->and(fn () => OwnerContext::withOwner($ownerB, function () use ($occurrenceA): TicketType {
            return TicketType::factory()->forHost(ticketingHost())->create([
                'ticketable_type' => $occurrenceA->getMorphClass(),
                'ticketable_id' => $occurrenceA->getKey(),
            ]);
        }))->toThrow(AuthorizationException::class);
});

it('isolates polymorphic, submission, series, and template records by owner', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    [$event, $submission, $attachment, $assignmentRequest, $report, $seriesRule, $templateItem] = OwnerContext::withOwner(
        $ownerA,
        function () use ($ownerA): array {
            $event = Event::factory()->create();
            $submission = EventSubmission::factory()->create([
                'target_type' => $ownerA->getMorphClass(),
                'target_id' => $ownerA->getKey(),
            ]);
            $series = EventSeries::factory()->create();
            $template = EventTemplate::factory()->create();

            return [
                $event,
                $submission,
                EventSubmissionAttachment::factory()->create([
                    'event_submission_id' => $submission->id,
                ]),
                app(SubmitAssignmentRequestAction::class)->handle(
                    $ownerA,
                    $ownerA,
                    'Manage my events.',
                ),
                EventReport::factory()->create([
                    'reportable_type' => $event->getMorphClass(),
                    'reportable_id' => $event->getKey(),
                    'event_id' => $event->id,
                ]),
                EventSeriesRule::factory()->create([
                    'event_series_id' => $series->id,
                ]),
                EventTemplateItem::factory()->create([
                    'event_template_id' => $template->id,
                ]),
            ];
        },
    );

    OwnerContext::withOwner($ownerA, function () use ($event, $ownerB, $submission): void {
        expect(EventSubmission::query()->count())->toBe(1)
            ->and(EventSubmissionAttachment::query()->count())->toBe(1)
            ->and(EventManagementAssignmentRequest::query()->count())->toBe(1)
            ->and(EventReport::query()->count())->toBe(1)
            ->and(EventSeriesRule::query()->count())->toBe(1)
            ->and(EventTemplateItem::query()->count())->toBe(1);

        expect(function () use ($event, $ownerB, $submission): void {
            $submission->target_type = $ownerB->getMorphClass();
            $submission->target_id = $ownerB->getKey();
            $submission->event_id = $event->id;
            $submission->save();
        })->toThrow(InvalidArgumentException::class);

        $submission->refresh();
    });

    OwnerContext::withOwner($ownerB, function () use ($assignmentRequest, $attachment, $report, $seriesRule, $submission, $templateItem): void {
        expect(EventSubmission::query()->count())->toBe(0)
            ->and(EventSubmissionAttachment::query()->count())->toBe(0)
            ->and(EventManagementAssignmentRequest::query()->count())->toBe(0)
            ->and(EventReport::query()->count())->toBe(0)
            ->and(EventSeriesRule::query()->count())->toBe(0)
            ->and(EventTemplateItem::query()->count())->toBe(0);

        foreach ([$submission, $attachment, $assignmentRequest, $report, $seriesRule, $templateItem] as $model) {
            expect(function () use ($model): void {
                $model->metadata = ['cross_owner_write' => true];
                $model->save();
            })->toThrow(AuthorizationException::class);
        }
    });
});
