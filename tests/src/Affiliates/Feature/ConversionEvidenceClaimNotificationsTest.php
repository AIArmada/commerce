<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimNotifications;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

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
