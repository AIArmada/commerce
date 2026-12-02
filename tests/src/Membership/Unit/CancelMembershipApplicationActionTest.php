<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\CancelMembershipApplicationAction;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Events\MembershipApplicationCancelled;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    request()->attributes->remove(OwnerContext::REQUEST_KEY);
    Event::fake([MembershipApplicationCancelled::class]);

    $this->subject = TestSubject::query()->create(['name' => 'Test Subject']);
    $this->applicant = User::query()->create([
        'name' => 'Applicant',
        'email' => 'applicant@app.com',
        'password' => 'secret',
    ]);
    $this->application = $this->withMembershipOwner(fn (): MembershipApplication => $this->createMembershipApplication([
        'subject_type' => $this->subject->getMorphClass(),
        'subject_id' => $this->subject->getKey(),
        'applicant_id' => $this->applicant->getKey(),
        'status' => ApplicationStatus::Pending,
        'justification' => 'Claiming this entity.',
    ]));
});

it('cancels a pending application', function (): void {
    CancelMembershipApplicationAction::make()->handle(application: $this->application);

    expect($this->application->fresh())
        ->status->toBe(ApplicationStatus::Cancelled)
        ->cancelled_at->not->toBeNull();
});

it('dispatches MembershipApplicationCancelled event', function (): void {
    CancelMembershipApplicationAction::make()->handle(application: $this->application);

    Event::assertDispatched(MembershipApplicationCancelled::class);
});

it('rejects cancelling an approved application', function (): void {
    $this->application->forceFill(['status' => ApplicationStatus::Approved])->save();

    expect(fn () => CancelMembershipApplicationAction::make()->handle(application: $this->application))
        ->toThrow(RuntimeException::class, 'Only pending membership applications can be cancelled.');
});

it('does not dispatch lifecycle side effects for a rolled back host transaction', function (): void {
    DB::beginTransaction();

    try {
        CancelMembershipApplicationAction::make()->handle(application: $this->application);
        Event::assertNotDispatched(MembershipApplicationCancelled::class);
    } finally {
        DB::rollBack();
    }

    Event::assertNotDispatched(MembershipApplicationCancelled::class);
    expect($this->application->fresh()->status)->toBe(ApplicationStatus::Pending);
});

it('does not report success or dispatch events when persistence is vetoed', function (): void {
    MembershipApplication::saving(static fn (): bool => false);

    try {
        expect(fn () => CancelMembershipApplicationAction::make()->handle(application: $this->application))
            ->toThrow(RuntimeException::class, 'Membership application cancellation was cancelled.');

        expect($this->application->fresh()->status)->toBe(ApplicationStatus::Pending);
        Event::assertNotDispatched(MembershipApplicationCancelled::class);
    } finally {
        MembershipApplication::flushEventListeners();
        MembershipApplication::clearBootedModels();
    }
});
