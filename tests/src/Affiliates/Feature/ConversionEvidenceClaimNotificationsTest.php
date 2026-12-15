<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimNotificationRecord;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimNotifications;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimNotificationTransport;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

uses(FreshPostgresSchema::class);

it('persists retryable notification handoff exactly once per claim history event and isolates owners', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', true);
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $actor = 'customer';
    $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
    $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
        if ($scope !== 'merchant-1') {
            return null;
        }

        return match ($operation) {
            'submit' => $actor === 'customer' ? $actor : null,
            'merchant_confirm' => $actor === 'merchant' ? $actor : null,
            'list_notifications', 'acknowledge_notification' => $actor === 'delivery-worker' ? $actor : null,
            default => null,
        };
    });
    app()->instance(ConversionEvidenceClaimAccess::class, $access);

    $claims = app(ConversionEvidenceClaims::class);
    $notifications = app(ConversionEvidenceClaimNotifications::class);
    $deadline = CarbonImmutable::now()->addDay();

    OwnerContext::withOwner($ownerA, function () use ($claims, $notifications, &$actor, $deadline, $ownerB): void {
        $submit = fn () => $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);
        $claim = $submit();
        expect($submit()->id)->toBe($claim->id);
        expect(fn () => $notifications->pending('merchant-1'))->toThrow(AuthorizationException::class);

        $actor = 'merchant';
        $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::MerchantConfirm, 'confirm', 1, 'receipt-2');

        $actor = 'delivery-worker';
        $pending = $notifications->pending('merchant-1');
        expect($pending)->toHaveCount(2)
            ->and($notifications->pending('merchant-1'))->toEqual($pending)
            ->and($pending[0]->claimId)->toBe($claim->id);
        expect(fn () => $notifications->pending('merchant-2'))->toThrow(AuthorizationException::class);

        OwnerContext::withOwner($ownerB, function () use ($notifications, $pending): void {
            expect($notifications->pending('merchant-1'))->toBe([]);
            expect(fn () => $notifications->acknowledge('merchant-1', $pending[0]->eventId))->toThrow(ModelNotFoundException::class);
        });

        $notifications->acknowledge('merchant-1', $pending[0]->eventId);
        $notifications->acknowledge('merchant-1', $pending[0]->eventId);
        expect($notifications->pending('merchant-1'))->toEqual([$pending[1]]);
        $notifications->acknowledge('merchant-1', $pending[1]->eventId);
        expect($notifications->pending('merchant-1'))->toBe([]);
    });
});

it('delivers only through an authorized host transport and retries unacknowledged records', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $actor = 'customer';
        $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
        $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
            if ($scope !== 'merchant-1') {
                return null;
            }

            return match ($operation) {
                'submit' => $actor === 'customer' ? $actor : null,
                'list_notifications' => in_array($actor, ['worker', 'read-only-worker'], true) ? $actor : null,
                'acknowledge_notification' => $actor === 'worker' ? $actor : null,
                default => null,
            };
        });
        app()->instance(ConversionEvidenceClaimAccess::class, $access);

        $claims = app(ConversionEvidenceClaims::class);
        $notifications = app(ConversionEvidenceClaimNotifications::class);
        $deadline = CarbonImmutable::now()->addDay();
        $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);
        $claims->submit('merchant-1', 'invoice-2', 'service_paid', 5000, 'MYR', 'receipt-2', 'submission-2', $deadline);

        $actor = 'worker';
        expect(fn () => $notifications->deliverPending('merchant-1'))->toThrow(RuntimeException::class);
        $pending = $notifications->pending('merchant-1');
        expect($pending)->toHaveCount(2);

        $transport = Mockery::mock(ConversionEvidenceClaimNotificationTransport::class);
        $attempts = [];
        $transport->shouldReceive('deliver')->times(3)->andReturnUsing(function (ConversionEvidenceClaimNotificationRecord $notification) use (&$attempts, $pending): bool {
            $attempts[] = $notification->eventId;

            return $notification->eventId !== $pending[0]->eventId || count(array_filter($attempts, fn (string $id): bool => $id === $notification->eventId)) > 1;
        });
        app()->instance(ConversionEvidenceClaimNotificationTransport::class, $transport);

        $actor = 'read-only-worker';
        expect(fn () => $notifications->deliverPending('merchant-1'))->toThrow(AuthorizationException::class)
            ->and($attempts)->toBe([]);

        $actor = 'worker';
        expect(fn () => $notifications->deliverPending('merchant-1'))->toThrow(RuntimeException::class, 'committed records')
            ->and($attempts)->toBe([]);

        DB::commit();

        try {
            expect($notifications->deliverPending('merchant-1'))->toBe(1)
                ->and($notifications->pending('merchant-1'))->toEqual([$pending[0]])
                ->and($notifications->deliverPending('merchant-1'))->toBe(0);

            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
            expect($notifications->deliverPending('merchant-1'))->toBe(1)
                ->and($notifications->deliverPending('merchant-1'))->toBe(0)
                ->and($attempts)->toBe([$pending[0]->eventId, $pending[1]->eventId, $pending[0]->eventId]);
        } finally {
            CarbonImmutable::setTestNow();
            DB::beginTransaction();
        }
    });
});
