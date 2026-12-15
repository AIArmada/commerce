<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsMembershipProducerTestCase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\ApplyForMembershipAction;
use AIArmada\Membership\Actions\ApproveMembershipApplicationAction;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Membership\Events\MembershipApplicationApproved;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(SignalsMembershipProducerTestCase::class);

it('observes committed membership approvals without exposing applicant or reviewer details', function (): void {
    Queue::fake();
    $owner = User::factory()->create();
    OwnerContext::withOwner($owner, function (): void {
        $property = TrackedProperty::query()->create(['name' => 'Membership producer', 'slug' => 'membership-producer']);
        $subject = TestSubject::query()->create(['name' => 'Test subject']);
        $reviewer = User::factory()->create();
        $apply = static fn (): MembershipApplication => ApplyForMembershipAction::run($subject, User::factory()->create(), 'Private application justification');
        $approve = static fn (MembershipApplication $application) => ApproveMembershipApplicationAction::run($application, $reviewer, MemberRole::Viewer, 'Private reviewer note');
        $denied = $apply();
        $allowed = $apply();
        $withdrawn = $apply();

        $approve($denied);
        expect($denied->fresh()->status)->toBe(ApplicationStatus::Approved)
            ->and($property->events()->count())->toBe(0);

        $consent = app(ManageSignalConsent::class);
        request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'membership-subject', ['analytics'], CarbonImmutable::now()->addDay()));

        expect(fn () => DB::transaction(function () use ($approve, $allowed, $property): void {
            $approve($allowed);
            expect($allowed->fresh()->status)->toBe(ApplicationStatus::Approved)
                ->and($property->events()->count())->toBe(0);

            throw new RuntimeException('rollback membership approval');
        }))->toThrow(RuntimeException::class, 'rollback membership approval');
        expect($allowed->fresh()->status)->toBe(ApplicationStatus::Pending)
            ->and($subject->members()->count())->toBe(1)
            ->and($property->events()->count())->toBe(0);

        $approve($allowed);

        app(ProcessSignalInbox::class)->run();

        expect($property->events()->where('event_name', 'membership.application.approved')->count())->toBe(1);
        event(new MembershipApplicationApproved($allowed->fresh()));
        $signal = $property->events()->where('event_name', 'membership.application.approved')->sole();
        expect($signal->source_event_id)->toBe(hash('sha256', $allowed->id))
            ->and($signal->owner_id)->toBe($property->owner_id)
            ->and($signal->owner_type)->toBe($property->owner_type)
            ->and($signal->properties)->toBeNull()
            ->and($signal->revenue_minor)->toBe(0)
            ->and($subject->members()->count())->toBe(2);

        $consent->withdraw($property->id, 'membership-subject');
        $approve($withdrawn);
        expect($withdrawn->fresh()->status)->toBe(ApplicationStatus::Approved)
            ->and($subject->members()->count())->toBe(3)
            ->and($property->events()->count())->toBe(1);
    });
});
