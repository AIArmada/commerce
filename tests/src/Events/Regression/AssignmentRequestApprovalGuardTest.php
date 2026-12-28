<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Events\Data\AssignmentRequestStatus;
use AIArmada\Events\Features\Governance\Actions\ApproveAssignmentRequestAction;
use AIArmada\Events\Features\Governance\Actions\RejectAssignmentRequestAction;
use AIArmada\Events\Features\Governance\Actions\SubmitAssignmentRequestAction;
use AIArmada\Events\Features\Governance\Models\EventManagementAssignment;
use Illuminate\Auth\Access\AuthorizationException;

beforeEach(function (): void {
    config()->set('events.owner.enabled', false);
});

it('approves a pending request exactly once', function (): void {
    $manageable = User::factory()->create();
    $requestor = User::factory()->create();
    $reviewer = User::factory()->create();

    $request = app(SubmitAssignmentRequestAction::class)->handle($manageable, $requestor, 'Please approve.');

    EventManagementAssignment::query()->create([
        'event_id' => null,
        'manageable_type' => $manageable->getMorphClass(),
        'manageable_id' => $manageable->getKey(),
        'manager_type' => $reviewer->getMorphClass(),
        'manager_id' => $reviewer->getKey(),
        'role' => 'manager',
    ]);

    app(ApproveAssignmentRequestAction::class)->handle($request, $reviewer);

    expect($request->fresh()->status)->toBe(AssignmentRequestStatus::Approved);

    expect(fn () => app(ApproveAssignmentRequestAction::class)->handle($request->fresh(), $reviewer))
        ->toThrow(RuntimeException::class, 'Only pending requests can be approved.');
});

it('rejects approvals for requests that no longer exist', function (): void {
    $manageable = User::factory()->create();
    $requestor = User::factory()->create();
    $reviewer = User::factory()->create();

    $request = app(SubmitAssignmentRequestAction::class)->handle($manageable, $requestor, 'Please approve.');
    $request->delete();

    expect(fn () => app(ApproveAssignmentRequestAction::class)->handle($request, $reviewer))
        ->toThrow(RuntimeException::class, 'The assignment request no longer exists.');
});

it('denies unauthorized reviewers when owner scoping is disabled', function (): void {
    $manageable = User::factory()->create();
    $requestor = User::factory()->create();
    $reviewer = User::factory()->create();

    $request = app(SubmitAssignmentRequestAction::class)->handle($manageable, $requestor, 'Please approve.');

    expect(fn () => app(ApproveAssignmentRequestAction::class)->handle($request, $reviewer))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(RejectAssignmentRequestAction::class)->handle($request, $reviewer, 'Not authorized.'))
        ->toThrow(AuthorizationException::class);

    expect($request->fresh()->status)->toBe(AssignmentRequestStatus::Pending);
});
