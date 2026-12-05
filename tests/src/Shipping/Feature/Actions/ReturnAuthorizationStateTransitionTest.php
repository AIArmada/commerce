<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Shipping\Feature\Actions;

use AIArmada\Shipping\Features\Returns\Api\ApproveReturn;
use AIArmada\Shipping\Features\Returns\Api\RejectReturn;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorization;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Spatie\ModelStates\Events\StateChanged;

function pendingReturnAuthorization(): ReturnAuthorization
{
    return ReturnAuthorization::query()->create([
        'status' => 'pending',
        'type' => 'return',
        'reason' => 'defective',
    ]);
}

describe('Return authorization state transitions', function (): void {
    it('approves through the state machine with audit fields', function (): void {
        Event::fake([StateChanged::class]);

        $approved = ReturnAuthorization::query()->findOrFail(app(ApproveReturn::class)->execute(pendingReturnAuthorization()->id, 'Looks valid', '11111111-1111-4111-8111-000000000001'));

        expect($approved->isApproved())->toBeTrue()
            ->and($approved->approved_at)->not->toBeNull()
            ->and($approved->approved_by)->toBe('11111111-1111-4111-8111-000000000001')
            ->and($approved->metadata['approval_notes'])->toBe('Looks valid');

        Event::assertDispatched(StateChanged::class);
    });

    it('rejects through the state machine with audit fields', function (): void {
        Event::fake([StateChanged::class]);

        $rejected = ReturnAuthorization::query()->findOrFail(app(RejectReturn::class)->execute(pendingReturnAuthorization()->id, 'Outside window', '11111111-1111-4111-8111-000000000002'));

        expect($rejected->isRejected())->toBeTrue()
            ->and($rejected->rejected_at)->not->toBeNull()
            ->and($rejected->rejected_by)->toBe('11111111-1111-4111-8111-000000000002')
            ->and($rejected->metadata['rejection_reason'])->toBe('Outside window');

        Event::assertDispatched(StateChanged::class);
    });

    it('refuses to approve or reject non-pending authorizations', function (): void {
        $approved = ReturnAuthorization::query()->findOrFail(app(ApproveReturn::class)->execute(pendingReturnAuthorization()->id));

        expect(fn () => app(ApproveReturn::class)->execute($approved->id))->toThrow(RuntimeException::class)
            ->and(fn () => app(RejectReturn::class)->execute($approved->id, 'Too late'))->toThrow(RuntimeException::class);
    });
});
