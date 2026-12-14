<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Actions\EvaluateVerifiedServiceEligibility;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceEligibility;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceEligibilityReader;
use Carbon\CarbonImmutable;

it('requires exact approved funding, disclosure, privacy, risk and regulated eligibility for every service route', function (): void {
    $event = new VerifiedMerchantEvent('pos', 'payment-1', 'merchant-1', 'invoice-1', 'service_paid', 10000, 'MYR', CarbonImmutable::now(), null);
    $reader = Mockery::mock(VerifiedServiceEligibilityReader::class);
    $approval = null;
    $reader->shouldReceive('read')->andReturnUsing(function () use (&$approval): ?VerifiedServiceEligibility {
        return $approval;
    });

    $policy = new EvaluateVerifiedServiceEligibility($reader);
    $make = static fn (string $industry, ?string $legal = null, bool $risk = true, bool $privacy = true, string $funding = 'fund-1', string $route = 'engine', ?string $terms = null, string $riskLevel = 'low', ?string $maker = null, ?string $checker = null): VerifiedServiceEligibility => new VerifiedServiceEligibility(
        $event->identityKey(),
        $terms ?? $event->identityTermsHash(),
        $route,
        'MY',
        $industry,
        'program-approval-1',
        $funding,
        'disclosure-1',
        'independent-risk-review-1',
        $riskLevel,
        $risk,
        $privacy,
        $legal,
        $maker,
        $checker,
    );

    expect($policy->approvalReference($event, 'engine'))->toBeNull();

    foreach ([$make('unknown'), $make('medical'), $make('legal'), $make('other_regulated'), $make('ordinary', risk: false), $make('ordinary', privacy: false), $make('ordinary', funding: ''), $make('ordinary', terms: str_repeat('0', 64)), $make('ordinary', riskLevel: 'unknown'), $make('ordinary', riskLevel: 'high'), $make('ordinary', riskLevel: 'high', maker: 'same', checker: 'same')] as $denied) {
        $approval = $denied;
        expect($policy->approvalReference($event, 'engine'))->toBeNull();
    }

    $approval = $make('ordinary');
    $accepted = $policy->approvalReference($event, 'engine');
    expect($accepted)->toBeString()->toHaveLength(64)
        ->and($policy->approvalReference($event, 'engine'))->toBe($accepted)
        ->and($policy->approvalReference($event, 'network'))->toBeNull()
        ->and($policy->approvalReference($event, 'incentive'))->toBeNull();

    $approval = $make('ordinary', riskLevel: 'high', maker: 'review-maker', checker: 'independent-checker');
    expect($policy->approvalReference($event, 'engine'))->toBeString()->toHaveLength(64);

    $approval = $make('medical', route: 'incentive');
    expect($policy->approvalReference($event, 'incentive'))->toBeNull();

    $approval = $make('medical', legal: 'qualified-legal-approval-1', route: 'incentive');
    expect($policy->approvalReference($event, 'incentive'))->toBeString()->toHaveLength(64);
});
