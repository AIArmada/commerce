<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\ApplyForMembershipAction;
use AIArmada\Membership\Actions\CancelMembershipApplicationAction;
use AIArmada\Membership\Actions\RejectMembershipApplicationAction;
use AIArmada\Membership\Contracts\MembershipApplicationNotifier;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Events\MembershipApplicationSubmitted;
use AIArmada\Membership\Exceptions\PendingApplicationExistsException;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    request()->attributes->remove(OwnerContext::REQUEST_KEY);
    Event::fake([MembershipApplicationSubmitted::class]);

    $this->subject = TestSubject::query()->create(['name' => 'Test Subject']);
    $this->user = User::query()->create([
        'name' => 'User',
        'email' => 'user@example.com',
        'password' => 'secret',
    ]);
});

it('creates a pending application', function (): void {
    $application = ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        justification: 'I want to manage this entity.',
    );

    expect($application)
        ->status->toBe(ApplicationStatus::Pending)
        ->justification->toBe('I want to manage this entity.')
        ->applicant_id->toBe($this->user->getKey());
});

it('rejects applications without justification', function (): void {
    $this->expectException(ValueError::class);

    ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        justification: '',
    );
});

it('dispatches MembershipApplicationSubmitted event', function (): void {
    ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        justification: 'Claiming this entity.',
    );

    Event::assertDispatched(MembershipApplicationSubmitted::class);
});

it('stores meta data with the application', function (): void {
    $meta = ['evidence_url' => 'https://example.com/proof.pdf'];

    $application = ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        justification: 'With evidence.',
        meta: $meta,
    );

    expect($application->meta)->toBe($meta);
});

it('associates application with the correct subject', function (): void {
    $application = ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        justification: 'Claiming this subject.',
    );

    expect($application)
        ->subject_type->toBe($this->subject->getMorphClass())
        ->subject_id->toBe($this->subject->getKey());
});

it('allows multiple applications on the same subject', function (): void {
    $user2 = User::query()->create([
        'name' => 'User 2',
        'email' => 'user2@example.com',
        'password' => 'secret',
    ]);

    $application1 = ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        justification: 'First application.',
    );

    $application2 = ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $user2,
        justification: 'Second application.',
    );

    expect($application1->id)->not->toBe($application2->id);
    expect(MembershipApplication::query()->where('subject_id', $this->subject->getKey())->count())->toBe(2);
});

it('rejects a pending application for the same subject and applicant', function (): void {
    ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        justification: 'First application.',
    );
    expect(fn () => ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->user,
        justification: 'Duplicate application.',
    ))->toThrow(PendingApplicationExistsException::class);

    expect(MembershipApplication::query()
        ->where('subject_id', $this->subject->getKey())
        ->where('applicant_id', $this->user->getKey())
        ->where('status', ApplicationStatus::Pending)
        ->count())->toBe(1);

    Event::assertDispatchedTimes(MembershipApplicationSubmitted::class, 1);
});

it('does not dispatch lifecycle side effects for a rolled back host transaction', function (): void {
    $notifier = Mockery::mock(MembershipApplicationNotifier::class);
    $notifier->shouldNotReceive('notifySubmitted');
    app()->instance(MembershipApplicationNotifier::class, $notifier);

    DB::beginTransaction();

    try {
        ApplyForMembershipAction::make()->handle(subject: $this->subject, user: $this->user, justification: 'Rolled back application.');
        Event::assertNotDispatched(MembershipApplicationSubmitted::class);
    } finally {
        DB::rollBack();
    }

    Event::assertNotDispatched(MembershipApplicationSubmitted::class);
    expect(MembershipApplication::query()->count())->toBe(0);
});

it('preserves repeated terminal applications while deduplicating pending applications', function (): void {
    foreach ([ApplicationStatus::Rejected, ApplicationStatus::Cancelled, ApplicationStatus::Rejected, ApplicationStatus::Cancelled] as $status) {
        $application = ApplyForMembershipAction::make()->handle($this->subject, $this->user, 'Application for membership.');

        if ($status === ApplicationStatus::Rejected) {
            RejectMembershipApplicationAction::make()->handle($application, $this->user);
        } else {
            CancelMembershipApplicationAction::make()->handle($application, $this->user);
        }

        expect($application->fresh()->status)->toBe($status);
    }

    ApplyForMembershipAction::make()->handle($this->subject, $this->user, 'Another application.');
    expect(fn () => ApplyForMembershipAction::make()->handle($this->subject, $this->user, 'Repeated application.'))
        ->toThrow(PendingApplicationExistsException::class);

    expect(MembershipApplication::query()->where('status', ApplicationStatus::Rejected)->count())->toBe(2)
        ->and(MembershipApplication::query()->where('status', ApplicationStatus::Cancelled)->count())->toBe(2)
        ->and(MembershipApplication::query()->where('status', ApplicationStatus::Pending)->count())->toBe(1);
});

it('enforces pending application uniqueness directly in the database', function (): void {
    $pending = ApplyForMembershipAction::make()->handle($this->subject, $this->user, 'First pending application.');

    expect(fn () => DB::transaction(fn () => $this->withMembershipOwner(fn () => $this->createMembershipApplication([
        'subject_type' => $pending->subject_type,
        'subject_id' => $pending->subject_id,
        'applicant_id' => $pending->applicant_id,
        'status' => ApplicationStatus::Pending,
        'justification' => 'Direct duplicate.',
    ]))))->toThrow(UniqueConstraintViolationException::class);
});

it('refuses applications attributed to a non-user model', function (): void {
    expect(fn () => ApplyForMembershipAction::make()->handle(
        subject: $this->subject,
        user: $this->subject,
        justification: 'Claiming this entity.',
    ))->toThrow(InvalidArgumentException::class, 'The actor must be a persisted instance');

    expect($this->subject->applications()->count())->toBe(0);
});

it('does not announce an application whose persistence is vetoed', function (): void {
    MembershipApplication::saving(static fn (): bool => false);
    $notifier = Mockery::mock(MembershipApplicationNotifier::class);
    $notifier->shouldNotReceive('notifySubmitted');
    app()->instance(MembershipApplicationNotifier::class, $notifier);

    expect(fn () => ApplyForMembershipAction::make()->handle($this->subject, $this->user, 'Vetoed application'))
        ->toThrow(RuntimeException::class, 'Membership application submission was cancelled.')
        ->and(MembershipApplication::query()->count())->toBe(0);

    Event::assertNotDispatched(MembershipApplicationSubmitted::class);
});

it('uses the configured application model for lifecycle writes and subject relations', function (): void {
    config()->set('membership.models.application', ConfiguredMembershipApplication::class);
    $savedStatuses = [];
    ConfiguredMembershipApplication::saved(static function (ConfiguredMembershipApplication $application) use (&$savedStatuses): void {
        $savedStatuses[] = $application->status;
    });

    $application = ApplyForMembershipAction::make()->handle($this->subject, $this->user, 'Configured application.');
    RejectMembershipApplicationAction::make()->handle($application, $this->user);

    expect($application)->toBeInstanceOf(ConfiguredMembershipApplication::class)
        ->and($this->subject->applications()->first())->toBeInstanceOf(ConfiguredMembershipApplication::class)
        ->and($savedStatuses)->toBe([ApplicationStatus::Pending, ApplicationStatus::Rejected]);
});

final class ConfiguredMembershipApplication extends MembershipApplication {}
