<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

it('keeps customer evidence and merchant assertions separate from independent corroboration and financial posting', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $claims = app(ConversionEvidenceClaims::class);
        $deadline = CarbonImmutable::now()->addDay();
        $submit = fn () => $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);

        expect($submit)->toThrow(AuthorizationException::class);

        $actor = 'customer-1';
        $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
        $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
            return $scope === 'merchant-1' ? $actor : null;
        });
        app()->instance(ConversionEvidenceClaimAccess::class, $access);

        $claim = $submit();
        expect($claim->status)->toBe('pending')
            ->and($claim->actorReference)->toBe('customer-1')
            ->and($claim->evidenceReference)->toBe('receipt-1')
            ->and($submit()->id)->toBe($claim->id);

        expect(fn () => $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5001, 'MYR', 'receipt-1', 'submission-1', $deadline))->toThrow(InvalidArgumentException::class);
        expect(fn () => $claims->read('merchant-2', $claim->id))->toThrow(ModelNotFoundException::class);

        expect(fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Reject, 'self-review', 1, reasonCode: 'invalid', appealDeadline: $deadline))->toThrow(AuthorizationException::class);

        $actor = 'merchant-staff';
        $confirmed = $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::MerchantConfirm, 'confirmation', 1, 'merchant-receipt');
        expect($confirmed->status)->toBe('merchant_confirmed')
            ->and($confirmed->verifiedRevenueMinor)->toBeNull();

        expect(fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Reject, 'merchant-review', 2, reasonCode: 'invalid', appealDeadline: $deadline))->toThrow(AuthorizationException::class);

        $actor = 'independent-reviewer';
        expect(fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::RequestEvidence, 'stale', 1, reasonCode: 'need_receipt'))->toThrow(InvalidArgumentException::class);
        expect(fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Corroborate, 'review', 2, reasonCode: 'verified', appealDeadline: $deadline))->toThrow(AuthorizationException::class);

        $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
        $verifier->shouldReceive('verify')->once()->with('merchant-1', 'invoice-1', 'service_paid')->andReturn(new VerifiedMerchantEvent('pos', 'payment-1', 'merchant-1', 'invoice-1', 'service_paid', 4000, 'MYR', CarbonImmutable::now()->subMinute(), null));
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);

        $review = fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Corroborate, 'review', 2, reasonCode: 'verified', appealDeadline: $deadline);
        $resolved = $review();
        expect($resolved->status)->toBe('corroborated')
            ->and($resolved->reportedMinor)->toBe(5000)
            ->and($resolved->verifiedRevenueMinor)->toBe(4000)
            ->and($review()->version)->toBe(3);

        $actor = 'customer-1';
        $appeal = $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Appeal, 'appeal', 3, 'receipt-2', 'amount_disputed');
        expect($appeal->status)->toBe('appealed')
            ->and($submit()->version)->toBe(1)
            ->and($claims->history('merchant-1', $claim->id))->toHaveCount(4)
            ->and($claims->history('merchant-1', $claim->id)[2]->actorReference)->toBe('independent-reviewer')
            ->and($claims->history('merchant-1', $claim->id)[2]->reasonCode)->toBe('verified')
            ->and(AffiliateConversion::query()->count())->toBe(0);
    });
});

it('does not expose global or another owner evidence through a permitted merchant scope', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', true);
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
    $access->shouldReceive('actorReference')->andReturn('customer-1');
    app()->instance(ConversionEvidenceClaimAccess::class, $access);
    $claims = app(ConversionEvidenceClaims::class);
    $deadline = CarbonImmutable::now()->addDay();
    $submit = fn () => $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);

    $global = OwnerContext::withOwner(null, $submit);
    $ownedA = OwnerContext::withOwner($ownerA, $submit);
    $ownedB = OwnerContext::withOwner($ownerB, $submit);

    expect($ownedA->id)->not->toBe($global->id)
        ->and($ownedA->id)->not->toBe($ownedB->id);

    OwnerContext::withOwner($ownerB, function () use ($claims, $global, $ownedA, $ownedB): void {
        expect(fn () => $claims->read('merchant-1', $ownedA->id))->toThrow(ModelNotFoundException::class);
        expect(fn () => $claims->history('merchant-1', $global->id))->toThrow(ModelNotFoundException::class);
        expect($claims->read('merchant-1', $ownedB->id)->id)->toBe($ownedB->id);
    });
});

it('paginates only host-authorized claims without exposing another claimant or scope', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $actor = 'customer-1';
        $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
        $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
            if ($scope !== 'merchant-1') {
                return null;
            }

            return match ($operation) {
                'submit', 'list_own' => $actor,
                'list_scope' => $actor === 'merchant-staff' ? $actor : null,
                'read' => $claimant === $actor || $actor === 'merchant-staff' ? $actor : null,
                default => null,
            };
        });
        app()->instance(ConversionEvidenceClaimAccess::class, $access);
        $claims = app(ConversionEvidenceClaims::class);
        $deadline = CarbonImmutable::now()->addDay();
        $first = $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);
        $second = $claims->submit('merchant-1', 'invoice-2', 'service_paid', 6000, 'MYR', 'receipt-2', 'submission-2', $deadline);
        $actor = 'customer-2';
        $other = $claims->submit('merchant-1', 'invoice-3', 'service_paid', 7000, 'MYR', 'receipt-3', 'submission-3', $deadline);

        expect(array_column($claims->listOwn('merchant-1'), 'id'))->toBe([$other->id]);
        expect(fn () => $claims->listForScope('merchant-1'))->toThrow(AuthorizationException::class);
        expect(fn () => $claims->listOwn('merchant-2'))->toThrow(AuthorizationException::class);

        $actor = 'customer-1';
        $ids = [$first->id, $second->id];
        sort($ids);
        expect(array_column($claims->listOwn('merchant-1', limit: 1), 'id'))->toBe([$ids[0]])
            ->and(array_column($claims->listOwn('merchant-1', $ids[0], 1), 'id'))->toBe([$ids[1]]);
        expect(fn () => $claims->listOwn('merchant-1', limit: 101))->toThrow(InvalidArgumentException::class);

        $actor = 'merchant-staff';
        expect($claims->listForScope('merchant-1'))->toHaveCount(3);
    });
});

it('enforces per-claim read authorization during scope listing', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $actor = 'customer-1';
        $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
        $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
            if ($scope !== 'merchant-1') {
                return null;
            }

            return match ($operation) {
                'submit', 'list_own' => $actor,
                'list_scope' => 'scope-lister',
                'read' => $claimant === 'customer-1' ? 'scope-lister' : null,
                default => null,
            };
        });
        app()->instance(ConversionEvidenceClaimAccess::class, $access);
        $claims = app(ConversionEvidenceClaims::class);
        $deadline = CarbonImmutable::now()->addDay();
        $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);

        $actor = 'customer-2';
        $claims->submit('merchant-1', 'invoice-2', 'service_paid', 6000, 'MYR', 'receipt-2', 'submission-2', $deadline);

        $actor = 'scope-lister';
        expect(fn () => $claims->listForScope('merchant-1'))->toThrow(AuthorizationException::class);
    });
});

it('preserves an outstanding independent evidence request when a merchant responds', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $actor = 'customer';
        $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
        $access->shouldReceive('actorReference')->andReturnUsing(function () use (&$actor): string {
            return $actor;
        });
        app()->instance(ConversionEvidenceClaimAccess::class, $access);
        $claims = app(ConversionEvidenceClaims::class);
        $claim = $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', CarbonImmutable::now()->addDay());

        $actor = 'reviewer';
        $requested = $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::RequestEvidence, 'request', 1, reasonCode: 'need_receipt');
        expect($requested->status)->toBe('evidence_requested');

        $actor = 'merchant';
        expect(fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::MerchantConfirm, 'confirm', 2, 'merchant-receipt', appealDeadline: CarbonImmutable::now()->addDay()))->toThrow(InvalidArgumentException::class);
        $confirmed = $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::MerchantConfirm, 'confirm', 2, 'merchant-receipt');
        expect($confirmed->status)->toBe('evidence_requested')
            ->and($confirmed->action)->toBe('merchant_confirm');

        $actor = 'customer';
        $provided = $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::ProvideEvidence, 'provide', 3, 'receipt-2');
        expect($provided->status)->toBe('pending')
            ->and($claims->history('merchant-1', $claim->id))->toHaveCount(4);
    });
});

it('requires a different reviewer for an appeal even after an additional evidence request', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $actor = 'customer';
        $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
        $access->shouldReceive('actorReference')->andReturnUsing(function () use (&$actor): string {
            return $actor;
        });
        app()->instance(ConversionEvidenceClaimAccess::class, $access);
        $claims = app(ConversionEvidenceClaims::class);
        $deadline = CarbonImmutable::now()->addDay();
        $claim = $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);

        $actor = 'original-reviewer';
        $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Reject, 'initial-rejection', 1, reasonCode: 'invalid', appealDeadline: $deadline);
        $actor = 'customer';
        $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Appeal, 'appeal', 2, 'receipt-2', 'disputed');

        $actor = 'original-reviewer';
        expect(fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Reject, 'self-review', 3, reasonCode: 'invalid', appealDeadline: $deadline))->toThrow(AuthorizationException::class)
            ->and(fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::RequestEvidence, 'self-request', 3, reasonCode: 'need_receipt'))->toThrow(AuthorizationException::class);

        $actor = 'appeal-reviewer';
        $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::RequestEvidence, 'appeal-request', 3, reasonCode: 'need_receipt');
        $actor = 'customer';
        $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::ProvideEvidence, 'provide', 4, 'receipt-3');

        $actor = 'original-reviewer';
        expect(fn () => $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Reject, 'self-review-after-request', 5, reasonCode: 'invalid', appealDeadline: $deadline))->toThrow(AuthorizationException::class);

        $actor = 'appeal-reviewer';
        $resolved = $claims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Reject, 'appeal-decision', 5, reasonCode: 'invalid', appealDeadline: $deadline);
        expect($resolved->version)->toBe(6)
            ->and($claims->history('merchant-1', $claim->id))->toHaveCount(6)
            ->and(AffiliateConversion::query()->count())->toBe(0);
    });
});
