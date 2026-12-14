<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventIdentity;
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
