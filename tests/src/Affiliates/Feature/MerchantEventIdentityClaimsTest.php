<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventCorrectionClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedInvoiceAllocation;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantCorrection;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventCorrection;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventIdentity;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventPosting;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantInvoiceLine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function merchantIdentityEvidence(string $reference, ?string $localOrderId = null, string $site = 'site-a', int $revenue = 5000): VerifiedMerchantEvent
{
    return new VerifiedMerchantEvent(
        provider: 'verified-provider',
        providerEventId: 'one-economic-event',
        scopeReference: $site,
        externalReference: $reference,
        eventType: 'purchase',
        revenueMinor: $revenue,
        currency: 'MYR',
        occurredAt: CarbonImmutable::parse('2026-12-14T10:00:00Z'),
        engineTouchAt: null,
        localOrderId: $localOrderId,
    );
}

test('remote event identity permits exact replay but not a different reference scope or amount', function (): void {
    $claims = app(MerchantEventIdentityClaims::class);
    expect(fn () => $claims->assertClaimed(merchantIdentityEvidence('remote-reference')))->toThrow(MerchantEventIdentityConflict::class)
        ->and(MerchantEventIdentity::query()->exists())->toBeFalse();

    $claims->assertOrClaim(merchantIdentityEvidence('remote-reference'));
    $claims->assertClaimed(merchantIdentityEvidence('remote-reference'));
    $claims->assertOrClaim(merchantIdentityEvidence('remote-reference'));

    expect(fn () => $claims->assertOrClaim(merchantIdentityEvidence('another-reference')))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $claims->assertOrClaim(merchantIdentityEvidence('remote-reference', site: 'site-b')))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $claims->assertOrClaim(merchantIdentityEvidence('remote-reference', revenue: 5001)))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $claims->assertClaimed(merchantIdentityEvidence('remote-reference', revenue: 5001)))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $claims->assertOrClaim(merchantIdentityEvidence('remote-reference', (string) Str::uuid())))->toThrow(MerchantEventIdentityConflict::class)
        ->and(MerchantEventIdentity::query()->count())->toBe(1);
});

test('native aliases remain bound to the same order before any conversion exists', function (): void {
    $claims = app(MerchantEventIdentityClaims::class);
    $order = (string) Str::uuid();
    $claims->assertOrClaim(merchantIdentityEvidence('native-reference', $order));
    $claims->assertOrClaim(merchantIdentityEvidence('provider-alias', $order));

    expect(fn () => $claims->assertOrClaim(merchantIdentityEvidence('provider-alias')))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $claims->assertOrClaim(merchantIdentityEvidence('provider-alias', (string) Str::uuid())))->toThrow(MerchantEventIdentityConflict::class)
        ->and(MerchantEventIdentity::query()->count())->toBe(1);

    $claim = MerchantEventIdentity::query()->sole();

    expect(fn () => $claim->forceFill(['terms_hash' => str_repeat('a', 64)])->save())->toThrow(LogicException::class)
        ->and(fn () => $claim->delete())->toThrow(LogicException::class);
});

function invoiceAllocationEvidence(string $provider, string $eventId, string $allocation, int $eligible, int $limit = 10000, string $currency = 'MYR', string $line = 'line-1', string $scope = 'site-a'): VerifiedMerchantEvent
{
    return new VerifiedMerchantEvent(
        provider: $provider,
        providerEventId: $eventId,
        scopeReference: $scope,
        externalReference: $eventId,
        eventType: 'installment_paid',
        revenueMinor: $eligible,
        currency: $currency,
        occurredAt: CarbonImmutable::parse('2026-12-14T10:00:00Z'),
        engineTouchAt: null,
        invoiceAllocation: new VerifiedInvoiceAllocation('invoice-1', $line, $allocation, $eligible + 100, $eligible, $limit),
    );
}

test('verified allocations cap cumulative invoice line value and reject duplicate cross-provider payment identities', function (): void {
    $claims = app(MerchantEventIdentityClaims::class);
    $deposit = invoiceAllocationEvidence('provider-a', 'deposit', 'allocation-1', 3000);
    $balance = invoiceAllocationEvidence('provider-b', 'balance', 'allocation-2', 7000);

    $claims->assertOrClaim($deposit);
    $claims->assertOrClaim($deposit);
    $claims->assertClaimed($deposit);

    expect(fn () => $claims->assertOrClaim(invoiceAllocationEvidence('provider-b', 'duplicate', 'allocation-1', 3000)))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $claims->assertOrClaim(invoiceAllocationEvidence('provider-b', 'changed-limit', 'allocation-2', 7000, 11000)))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $claims->assertOrClaim(invoiceAllocationEvidence('provider-b', 'currency-drift', 'allocation-2', 7000, currency: 'USD')))->toThrow(MerchantEventIdentityConflict::class);

    $claims->assertOrClaim($balance);
    $claims->assertClaimed($balance);

    expect(fn () => $claims->assertOrClaim(invoiceAllocationEvidence('provider-a', 'overpayment', 'allocation-3', 1)))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $claims->assertClaimed(invoiceAllocationEvidence('provider-a', 'overpayment', 'allocation-3', 1)))->toThrow(MerchantEventIdentityConflict::class)
        ->and(MerchantEventIdentity::query()->count())->toBe(2)
        ->and(MerchantInvoiceLine::query()->sole()->claimed_minor)->toBe(10000);

    $claims->assertOrClaim(invoiceAllocationEvidence('provider-a', 'second-line', 'allocation-1', 4000, line: 'line-2'));
    $claims->assertOrClaim(invoiceAllocationEvidence('provider-a', 'other-merchant', 'allocation-1', 4000, scope: 'site-b'));

    expect(MerchantInvoiceLine::query()->count())->toBe(3)
        ->and(MerchantEventIdentity::query()->count())->toBe(4);
});

test('itemized payment events fail closed without matching eligible allocation evidence', function (): void {
    $claims = app(MerchantEventIdentityClaims::class);
    $event = new VerifiedMerchantEvent(
        provider: 'provider-a',
        providerEventId: 'unallocated',
        scopeReference: 'site-a',
        externalReference: 'unallocated',
        eventType: 'invoice_line_paid',
        revenueMinor: 5000,
        currency: 'MYR',
        occurredAt: CarbonImmutable::parse('2026-12-14T10:00:00Z'),
        engineTouchAt: null,
    );

    expect(fn () => $claims->assertOrClaim($event))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => new VerifiedInvoiceAllocation('invoice', 'line', 'payment', 1000, 1001, 2000))->toThrow(InvalidArgumentException::class)
        ->and(MerchantEventIdentity::query()->exists())->toBeFalse()
        ->and(MerchantInvoiceLine::query()->exists())->toBeFalse();
});

test('verified remote economic events bind one immutable financial route within acceptance', function (): void {
    $claims = app(MerchantEventIdentityClaims::class);
    $event = merchantIdentityEvidence('remote-reference');
    $claims->assertOrClaim($event);
    $connection = (new MerchantEventPosting)->getConnection();

    $connection->transaction(function () use ($claims, $event, $connection): void {
        expect(fn () => $claims->assertPostingRoute($event, 'engine', spl_object_id($connection)))->toThrow(MerchantEventIdentityConflict::class);
        $claims->bindPosting($event, 'engine', spl_object_id($connection));
        $claims->bindPosting($event, 'engine', spl_object_id($connection));
        $claims->assertPostingRoute($event, 'engine', spl_object_id($connection));
        expect(fn () => $claims->assertPostingRoute($event, 'network', spl_object_id($connection)))->toThrow(MerchantEventIdentityConflict::class);

        expect(fn () => $claims->bindPosting($event, 'network', spl_object_id($connection)))->toThrow(MerchantEventIdentityConflict::class);
    });

    $alias = new VerifiedMerchantEvent('other-provider', 'other-event', 'site-a', 'remote-reference', 'purchase', 5000, 'MYR', $event->occurredAt, null);
    $claims->assertOrClaim($alias);

    expect(fn () => $connection->transaction(fn () => $claims->bindPosting($alias, 'network', spl_object_id($connection))))->toThrow(MerchantEventIdentityConflict::class)
        ->and(MerchantEventPosting::query()->count())->toBe(1);

    $posting = MerchantEventPosting::query()->sole();
    expect(fn () => $posting->update(['route' => 'network']))->toThrow(LogicException::class)
        ->and(fn () => $posting->delete())->toThrow(LogicException::class);
});

test('verified corrections share the original immutable financial route and reject cross-provider aliases', function (): void {
    $events = app(MerchantEventIdentityClaims::class);
    $corrections = app(MerchantEventCorrectionClaims::class);
    $event = merchantIdentityEvidence('remote-reference');
    $events->assertOrClaim($event);
    $connection = (new MerchantEventPosting)->getConnection();
    $connection->transaction(fn () => $events->bindPosting($event, 'engine', spl_object_id($connection)));
    $correction = new VerifiedMerchantCorrection('provider', 'refund-1', $event->provider, $event->providerEventId, $event->scopeReference, $event->externalReference, $event->eventType, 'refund-reference', 'adjust', 5000, 4000, 'MYR', $event->occurredAt);

    expect(fn () => $connection->transaction(fn () => $corrections->assertClaimed($correction, 'engine', spl_object_id($connection))))->toThrow(MerchantEventIdentityConflict::class)
        ->and(fn () => $corrections->assertOrClaim($correction, 'network'))->toThrow(MerchantEventIdentityConflict::class);

    $corrections->assertOrClaim($correction, 'engine');
    $corrections->assertOrClaim($correction, 'engine');
    $connection->transaction(fn () => $corrections->assertClaimed($correction, 'engine', spl_object_id($connection)));

    $alias = new VerifiedMerchantCorrection('other-provider', 'refund-2', $event->provider, $event->providerEventId, $event->scopeReference, $event->externalReference, $event->eventType, 'refund-reference', 'adjust', 5000, 4000, 'MYR', $event->occurredAt);

    expect(fn () => $corrections->assertOrClaim($alias, 'engine'))->toThrow(MerchantEventIdentityConflict::class)
        ->and(MerchantEventCorrection::query()->count())->toBe(1)
        ->and(fn () => MerchantEventCorrection::query()->sole()->update(['route' => 'network']))->toThrow(LogicException::class);
});
