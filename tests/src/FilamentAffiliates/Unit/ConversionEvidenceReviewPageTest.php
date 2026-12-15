<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimDeadlines;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Pages\ConversionEvidenceReviewPage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('routes an authorized operator review through native claim history without a financial mutation', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    Gate::define('affiliate.evidence.review', fn (User $actor): bool => $actor->is($user));

    $actor = 'customer';
    $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
    $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
        if ($scope !== 'merchant-1') {
            return null;
        }

        return match ($operation) {
            'submit' => $actor === 'customer' ? $actor : null,
            'list_scope', 'read', 'reject' => $actor === 'reviewer' ? $actor : null,
            default => null,
        };
    });
    app()->instance(ConversionEvidenceClaimAccess::class, $access);
    $deadline = CarbonImmutable::now()->addDay();
    $deadlines = Mockery::mock(ConversionEvidenceClaimDeadlines::class);
    $deadlines->shouldReceive('appealDeadline')->once()->andReturn($deadline);
    app()->instance(ConversionEvidenceClaimDeadlines::class, $deadlines);

    OwnerContext::withOwner(null, function () use (&$actor, $deadline): void {
        $claims = app(ConversionEvidenceClaims::class);
        $claim = $claims->submit('merchant-1', 'invoice-1', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);

        $actor = 'reviewer';
        $page = new ConversionEvidenceReviewPage;
        expect(ConversionEvidenceReviewPage::canAccess())->toBeTrue();
        $page->scopeReference = 'merchant-1';
        $page->loadScope();
        $page->selectClaim($claim->id);
        expect($page->getViewData()['claims'])->toHaveCount(1)
            ->and($page->expectedVersion)->toBe(1);

        $page->reviewAction = 'reject';
        $page->reasonCode = 'invalid_evidence';
        $page->applyReview();
        expect($page->expectedVersion)->toBe(2)
            ->and($page->getViewData()['history'])->toHaveCount(2)
            ->and($claims->read('merchant-1', $claim->id)->status)->toBe('rejected');
    });

    Gate::define('affiliate.evidence.review', fn (): bool => false);
    expect(fn () => (new ConversionEvidenceReviewPage)->loadScope())->toThrow(HttpException::class);
});

it('renders and rehydrates the operator workflow without switching the active scope through pagination', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    Gate::define('affiliate.evidence.review', fn (User $actor): bool => $actor->is($user));

    $actor = 'customer';
    $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
    $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
        if ($scope !== 'merchant-1') {
            return null;
        }

        return match ($operation) {
            'submit' => $actor === 'customer' ? $actor : null,
            'list_scope', 'read', 'reject' => $actor === 'reviewer' ? $actor : null,
            default => null,
        };
    });
    app()->instance(ConversionEvidenceClaimAccess::class, $access);
    $deadline = CarbonImmutable::now()->addDay();
    $deadlines = Mockery::mock(ConversionEvidenceClaimDeadlines::class);
    $deadlines->shouldReceive('appealDeadline')->once()->andReturn($deadline);
    app()->instance(ConversionEvidenceClaimDeadlines::class, $deadlines);

    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);

    $owner = OwnerContext::resolve();
    expect($owner)->not->toBeNull();

    OwnerContext::withOwner($owner, function () use (&$actor, $deadline): void {
        $claims = app(ConversionEvidenceClaims::class);
        $claim = $claims->submit('merchant-1', 'rendered-invoice', 'service_paid', 5000, 'MYR', 'receipt-1', 'submission-1', $deadline);

        $actor = 'reviewer';
        $component = Livewire::test(ConversionEvidenceReviewPage::class)
            ->assertSee('Merchant scope reference')
            ->set('scopeReference', '')
            ->call('loadScope')
            ->assertHasErrors('scopeReference')
            ->set('scopeReference', 'merchant-1')
            ->call('loadScope')
            ->assertHasNoErrors()
            ->assertSet('activeScope', 'merchant-1')
            ->assertSee('rendered-invoice')
            ->call('selectClaim', $claim->id)
            ->assertSee('Immutable claim history')
            ->assertSet('expectedVersion', 1)
            ->set('reasonCode', 'old-draft')
            ->set('scopeReference', 'merchant-2')
            ->call('nextPage', $claim->id)
            ->assertSet('activeScope', 'merchant-1')
            ->assertSet('claimId', null)
            ->assertSet('reasonCode', '')
            ->call('firstPage')
            ->assertSet('activeScope', 'merchant-1')
            ->assertSee('rendered-invoice')
            ->call('selectClaim', $claim->id)
            ->set('reviewAction', 'reject')
            ->set('reasonCode', 'invalid_evidence')
            ->call('applyReview')
            ->assertHasNoErrors()
            ->assertSet('expectedVersion', 2)
            ->assertSee('rejected');

        expect($claims->read('merchant-1', $claim->id)->status)->toBe('rejected');
        Gate::define('affiliate.evidence.review', fn (): bool => false);
        $component->call('firstPage')->assertForbidden();
    });
});
