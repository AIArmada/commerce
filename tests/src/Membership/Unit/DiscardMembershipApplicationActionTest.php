<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Membership\Actions\DiscardMembershipApplicationAction;
use AIArmada\Membership\Enums\ApplicationStatus;
use AIArmada\Membership\Models\MembershipApplication;
use AIArmada\Membership\Tests\Fixtures\TestSubject;
use AIArmada\Membership\Tests\MembershipTestCase;
use Illuminate\Validation\ValidationException;

uses(MembershipTestCase::class);

beforeEach(function (): void {
    request()->attributes->remove(OwnerContext::REQUEST_KEY);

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

it('discards a pending application after calling host cleanup', function (): void {
    $id = (string) $this->application->getKey();
    $cleaned = false;

    DiscardMembershipApplicationAction::make()->handle($id, function (MembershipApplication $application) use ($id, &$cleaned): void {
        expect($application->getKey())->toBe($id);
        $cleaned = true;
    });

    expect($cleaned)->toBeTrue()
        ->and($this->application->fresh())->toBeNull();
});

it('rejects discarding a non-pending application without invoking cleanup', function (): void {
    $this->application->forceFill(['status' => ApplicationStatus::Approved])->save();

    expect(fn () => DiscardMembershipApplicationAction::make()->handle((string) $this->application->getKey(), static function (): never {
        throw new LogicException('Cleanup must not be invoked.');
    }))->toThrow(ValidationException::class);

    expect($this->application->fresh()->status)->toBe(ApplicationStatus::Approved);
});

it('retains an application when host cleanup fails', function (): void {
    expect(fn () => DiscardMembershipApplicationAction::make()->handle((string) $this->application->getKey(), static function (): never {
        throw new RuntimeException('Cleanup failed.');
    }))->toThrow(RuntimeException::class, 'Cleanup failed.');

    expect($this->application->fresh()->status)->toBe(ApplicationStatus::Pending);
});
